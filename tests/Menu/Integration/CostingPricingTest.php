<?php

declare(strict_types=1);

namespace App\Tests\Menu\Integration;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Menu\Entity\Dish;
use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Menu\Enum\PricingMode;
use App\Menu\Service\PricingService;
use App\Menu\Service\RecipeService;
use App\Order\Entity\CustomerOrder;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\OrderItem;
use App\Order\Entity\RestaurantTable;
use App\Order\Enum\OrderItemStatus;
use App\Order\Enum\OrderStatus;
use App\Purchasing\Entity\PurchasedProduct;
use App\Purchasing\Entity\Supplier;
use App\Purchasing\Service\PurchaseService;
use App\Shared\Enum\Capability;
use App\Shared\Enum\Unit;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use App\Stock\Service\ProductionService;
use App\Stock\Service\StockService;
use App\Stock\Service\WasteService;
use App\Tests\Shared\Support\BusinessTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class CostingPricingTest extends BusinessTestCase
{
    private int $reference = 0;

    public function testRecipeAndPurchaseChangesRefreshCurrentDishCostWithoutChangingItsApprovedPrice(): void
    {
        $manager = $this->staff();
        $ingredient = $this->receivedRaw($manager, 'Direct ingredient', '100.000', '12.50');
        $dish = $this->dish($manager, $ingredient);
        self::assertSame('1.25000000', $this->dishCost($dish));

        $this->recipes()->setDishRecipe($manager, $dish->getId(), 'Use a larger direct portion.', [$ingredient->getId() => '12.500']);
        self::assertSame('1.56250000', $this->dishCost($dish));
        $this->receive($manager, $ingredient, '100.000', '25.00');
        self::assertSame('0.18750000', $this->unitCost($ingredient));
        self::assertSame('2.34375000', $this->dishCost($dish));
        self::assertSame('65.00', $this->dishPrice($dish));
        self::assertSame('2.34375000', Decimal::cost($this->prices()->estimate($manager, $dish->getId())->exactCost));
    }

    public function testPreparedDishUsesItsPhysicalValuationUntilActualProductionChangesItsWeightedAverage(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, 'Raw preparation input', '1000.000', '100.00');
        $prepared = $this->recipes()->createIngredient(
            $manager, 'Physically stocked preparation', IngredientType::Prepared, Unit::Gram,
            recipe: 'Produce the direct measured recipe.', yieldQuantity: '1000.000', components: [$raw->getId() => '1000.000'],
        );
        self::getContainer()->get(ProductionService::class)->confirm($manager, $prepared->getId(), '100.000', '100.000');
        $preparedDish = $this->dish($manager, $prepared);
        $rawDish = $this->dish($manager, $raw);
        self::assertSame('0.10000000', $this->unitCost($prepared));
        self::assertSame('1.00000000', $this->dishCost($preparedDish));

        $this->receive($manager, $raw, '1000.000', '200.00');
        self::assertSame('0.15263158', $this->unitCost($raw));
        self::assertSame('1.52631580', $this->dishCost($rawDish));
        self::assertSame('0.10000000', $this->unitCost($prepared));
        self::assertSame('1.00000000', $this->dishCost($preparedDish));

        self::getContainer()->get(ProductionService::class)->confirm($manager, $prepared->getId(), '100.000', '50.000');
        self::assertSame('150.000', $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$prepared->getId()]));
        self::assertSame('0.16842105', $this->unitCost($prepared));
        self::assertSame('1.68421050', $this->dishCost($preparedDish));
        self::assertSame('65.00', $this->dishPrice($preparedDish));
    }

    public function testAutomaticPricesRequireManagerApprovalAndCategoryApplyLeavesManualPricesAlone(): void
    {
        $manager = $this->staff();
        $ingredient = $this->receivedRaw($manager, 'Pricing input', '1000.000', '100.00');
        $this->recipes()->setPricingRule($manager, 'MAIN_COURSE', '60.0000');
        $automatic = $this->dish($manager, $ingredient, '400.000', '95.00', PricingMode::Automatic);
        $manual = $this->dish($manager, $ingredient, '400.000', '77.00');
        self::assertSame('100.00', $this->prices()->suggest($manager, $automatic->getId()));
        self::assertSame('95.00', $this->dishPrice($automatic));
        $this->prices()->applyAutomatic($manager, $automatic->getId());
        self::assertSame('100.00', $this->dishPrice($automatic));
        try {
            $this->prices()->applyAutomatic($manager, $manual->getId());
            self::fail('Automatic application must not overwrite a manual price.');
        } catch (BusinessRuleViolation) {
            self::assertSame('77.00', $this->dishPrice($manual));
        }

        $this->receive($manager, $ingredient, '1000.000', '200.00');
        self::assertSame('60.00000000', $this->dishCost($automatic));
        self::assertSame('100.00', $this->dishPrice($automatic));
        self::assertSame('77.00', $this->dishPrice($manual));
        $this->recipes()->setPricingRule($manager, 'MAIN_COURSE', '70.0000');
        self::assertSame('100.00', $this->dishPrice($automatic));
        self::assertSame('200.00', $this->prices()->suggest($manager, $automatic->getId()));
        self::assertSame([$automatic->getId() => '200.00'], $this->prices()->applyCategory($manager, 'MAIN_COURSE'));
        self::assertSame('200.00', $this->dishPrice($automatic));
        self::assertSame('77.00', $this->dishPrice($manual));

        $this->prices()->setManualPrice($manager, $automatic->getId(), '123.45');
        self::assertSame('MANUAL', $this->db()->fetchOne('SELECT pricing_mode FROM dish WHERE id = ?', [$automatic->getId()]));
        $this->prices()->setMode($manager, $automatic->getId(), PricingMode::Automatic);
        self::assertSame('123.45', $this->dishPrice($automatic));
        $this->prices()->applyAutomatic($manager, $automatic->getId());
        self::assertSame('200.00', $this->dishPrice($automatic));
    }

    public function testCategoryApprovalRollsBackAllPricesWhenAnyEligibleDishHasUnknownCost(): void
    {
        $manager = $this->staff();
        $known = $this->receivedRaw($manager, 'Known category input', '1000.000', '100.00');
        $unknown = $this->recipes()->createIngredient($manager, 'Unknown category input', IngredientType::Raw, Unit::Gram);
        $this->recipes()->setPricingRule($manager, 'MAIN_COURSE', '60.0000');
        $first = $this->dish($manager, $known, '400.000', '55.00', PricingMode::Automatic);
        $second = $this->dish($manager, $unknown, '10.000', '65.00', PricingMode::Automatic);
        try {
            $this->prices()->applyCategory($manager, 'MAIN_COURSE');
            self::fail('Unknown valuation must prevent partial category approval.');
        } catch (BusinessRuleViolation) {
            self::assertSame('55.00', $this->dishPrice($first));
            self::assertSame('65.00', $this->dishPrice($second));
        }

        $this->prices()->setMode($manager, $second->getId(), PricingMode::Manual);
        self::assertSame([$first->getId() => '100.00'], $this->prices()->applyCategory($manager, 'MAIN_COURSE'));
        self::assertSame('65.00', $this->dishPrice($second));
    }

    public function testUnknownAndNeverProducedIngredientsAreNotReportedAsFreeFood(): void
    {
        $manager = $this->staff();
        $unknown = $this->recipes()->createIngredient($manager, 'Never valued raw input', IngredientType::Raw, Unit::Gram);
        $rawDish = $this->dish($manager, $unknown);
        $estimate = $this->prices()->estimate($manager, $rawDish->getId());
        self::assertFalse($estimate->known());
        self::assertNull($estimate->exactCost);
        self::assertSame([$unknown->getId()], $estimate->unknownIngredientIds);
        $knownRaw = $this->receivedRaw($manager, 'Known recipe component', '100.000', '10.00');
        $prepared = $this->recipes()->createIngredient(
            $manager, 'Never produced preparation', IngredientType::Prepared, Unit::Gram,
            recipe: 'This recipe has never been physically produced.', yieldQuantity: '100.000', components: [$knownRaw->getId() => '100.000'],
        );
        $preparedDish = $this->dish($manager, $prepared);
        $estimate = $this->prices()->estimate($manager, $preparedDish->getId());
        self::assertFalse($estimate->known());
        self::assertSame([$prepared->getId()], $estimate->unknownIngredientIds);
        $this->recipes()->setPricingRule($manager, 'MAIN_COURSE', '60.0000');
        $this->expectException(BusinessRuleViolation::class);
        $this->prices()->suggest($manager, $preparedDish->getId());
    }

    public function testKnownFreeReceiptsCanProduceAnExplicitZeroCostAndZeroSuggestedPrice(): void
    {
        $manager = $this->staff();
        $free = $this->receivedRaw($manager, 'Known free ingredient', '100.000', '0.00');
        $dish = $this->dish($manager, $free, mode: PricingMode::Automatic);
        $this->recipes()->setPricingRule($manager, 'MAIN_COURSE', '60.0000');
        $estimate = $this->prices()->estimate($manager, $dish->getId());
        self::assertTrue($estimate->known());
        self::assertSame([], $estimate->unknownIngredientIds);
        self::assertSame('0.00000000', Decimal::cost($estimate->exactCost));
        self::assertSame('0.00', $this->prices()->suggest($manager, $dish->getId()));
        $this->prices()->applyAutomatic($manager, $dish->getId());
        self::assertSame('0.00', $this->dishPrice($dish));
    }

    public function testZeroStockRetainsItsLastKnownValuationForCurrentEstimates(): void
    {
        $manager = $this->staff();
        $ingredient = $this->receivedRaw($manager, 'Exhausted but valued input', '100.000', '10.00');
        $dish = $this->dish($manager, $ingredient);
        self::getContainer()->get(WasteService::class)->declare($manager, $ingredient->getId(), '100.000', Unit::Gram, 'End of usable stock.');
        self::assertSame('0.000', $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        $estimate = $this->prices()->estimate($manager, $dish->getId());
        self::assertTrue($estimate->known());
        self::assertSame('1.00000000', Decimal::cost($estimate->exactCost));
        self::assertSame('1.00000000', $this->dishCost($dish));
    }

    public function testSuggestedPriceUsesUnroundedDirectCostAtNearHundredPercentMargin(): void
    {
        $manager = $this->staff();
        $whole = $this->receivedRaw($manager, 'Whole unit cost', '1.000', '1.00');
        $tiny = $this->receivedRaw($manager, 'Tiny base unit cost', '1000000.000', '0.01');
        $dish = $this->recipes()->createDish(
            $manager, 'Precision boundary dish', 'MAIN_COURSE', '17.00', PricingMode::Automatic,
            recipe: 'Preserve the exact direct ingredient sum.', ingredients: [$whole->getId() => '1.000', $tiny->getId() => '0.990'], active: true,
        );
        $this->recipes()->setPricingRule($manager, 'MAIN_COURSE', '99.9998');
        self::assertSame('1.00000001', $this->dishCost($dish));
        self::assertSame('1.0000000099', $this->prices()->estimate($manager, $dish->getId())->exactCost);
        self::assertSame('500000.00', $this->prices()->suggest($manager, $dish->getId()));
        self::assertSame('17.00', $this->dishPrice($dish));
        $this->prices()->applyAutomatic($manager, $dish->getId());
        self::assertSame('500000.00', $this->dishPrice($dish));
    }

    public function testCurrentCatalogAndValuationChangesPreserveServedPriceRequirementsAndCosts(): void
    {
        $manager = $this->staff();
        $ingredient = $this->receivedRaw($manager, 'Historical consumption input', '100.000', '12.50');
        $dish = $this->dish($manager, $ingredient);
        [$itemId, $requirementId] = $this->servedSnapshot($manager, $dish->getId(), $ingredient->getId());
        $this->receive($manager, $ingredient, '100.000', '25.00');
        $this->recipes()->setDishRecipe($manager, $dish->getId(), 'A different current portion.', [$ingredient->getId() => '20.000']);
        $this->prices()->setManualPrice($manager, $dish->getId(), '70.99');

        self::assertSame('0.19078947', $this->unitCost($ingredient));
        self::assertSame('3.81578940', $this->dishCost($dish));
        self::assertSame('70.99', $this->dishPrice($dish));
        self::assertSame('65.00', $this->db()->fetchOne('SELECT unit_price FROM order_item WHERE id = ?', [$itemId]));
        self::assertSame('1.25000000', $this->db()->fetchOne('SELECT unit_cost FROM order_item WHERE id = ?', [$itemId]));
        self::assertSame('10.000', $this->db()->fetchOne('SELECT quantity FROM order_ingredient WHERE id = ?', [$requirementId]));
        self::assertSame('0.12500000', $this->db()->fetchOne('SELECT unit_cost_snapshot FROM order_ingredient WHERE id = ?', [$requirementId]));
        self::assertSame('-10.000', $this->db()->fetchOne('SELECT quantity FROM stock_movement WHERE order_ingredient_id = ?', [$requirementId]));
        self::assertSame('0.12500000', $this->db()->fetchOne('SELECT unit_cost_snapshot FROM stock_movement WHERE order_ingredient_id = ?', [$requirementId]));
        self::assertSame('0.000', $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
    }

    #[DataProvider('restrictedPricingOperations')]
    public function testCostAndPriceOperationsAreManagerOnly(UserRole $role, string $operation): void
    {
        $manager = $this->staff();
        $actor = $this->staff($role);
        $ingredient = $this->receivedRaw($manager, 'Restricted cost input', '1000.000', '100.00');
        $dish = $this->dish($manager, $ingredient, mode: PricingMode::Automatic);
        $this->recipes()->setPricingRule($manager, 'MAIN_COURSE', '60.0000');
        $this->expectException(AccessDeniedException::class);
        match ($operation) {
            'estimate' => $this->prices()->estimate($actor, $dish->getId()),
            'suggest' => $this->prices()->suggest($actor, $dish->getId()),
            'applyAutomatic' => $this->prices()->applyAutomatic($actor, $dish->getId()),
            'applyCategory' => $this->prices()->applyCategory($actor, 'MAIN_COURSE'),
            'setManualPrice' => $this->prices()->setManualPrice($actor, $dish->getId(), '20.00'),
            'setMode' => $this->prices()->setMode($actor, $dish->getId(), PricingMode::Manual),
            'refreshAllCosts' => $this->prices()->refreshAllCosts($actor),
        };
    }

    public static function restrictedPricingOperations(): iterable
    {
        foreach ([UserRole::Chef, UserRole::Waiter] as $role) {
            foreach (['estimate', 'suggest', 'applyAutomatic', 'applyCategory', 'setManualPrice', 'setMode', 'refreshAllCosts'] as $operation) {
                yield $role->value.'/'.$operation => [$role, $operation];
            }
        }
    }

    public function testAStaleDeactivatedManagerCannotReadFinancialEstimates(): void
    {
        $manager = $this->staff();
        $ingredient = $this->receivedRaw($manager, 'Stale actor input', '100.000', '10.00');
        $dish = $this->dish($manager, $ingredient);
        $this->db()->executeStatement('UPDATE app_user SET is_active = false WHERE id = ?', [$manager->getId()]);
        $this->expectException(AccessDeniedException::class);
        $this->prices()->estimate($manager, $dish->getId());
    }

    private function receivedRaw(User $manager, string $name, string $quantity, string $price): Ingredient
    {
        $ingredient = $this->recipes()->createIngredient($manager, $name, IngredientType::Raw, Unit::Gram);
        $this->receive($manager, $ingredient, $quantity, $price);

        return $ingredient;
    }

    private function receive(User $manager, Ingredient $ingredient, string $packageQuantity, string $price): void
    {
        $reference = ++$this->reference;
        $supplier = new Supplier('Valuation supplier '.$reference);
        $product = new PurchasedProduct($this->em()->getReference(Ingredient::class, $ingredient->getId()), 'Valuation product '.$reference, $packageQuantity);
        $this->save($supplier, $product);
        $purchases = self::getContainer()->get(PurchaseService::class);
        $purchase = $purchases->create($manager, $supplier->getId(), [
            ['productId' => $product->getId(), 'quantity' => '1.000', 'unitPrice' => $price],
        ]);
        $purchases->order($manager, $purchase->getId());
        $purchases->receive($manager, $purchase->getId());
    }

    private function dish(User $manager, Ingredient $ingredient, string $quantity = '10.000', string $price = '65.00', PricingMode $mode = PricingMode::Manual): Dish
    {
        return $this->recipes()->createDish(
            $manager, 'Valued dish '.++$this->reference, 'MAIN_COURSE', $price, $mode,
            recipe: 'Use only the direct ingredient.', ingredients: [$ingredient->getId() => $quantity], active: true,
        );
    }

    /** @return array{int, int} */
    private function servedSnapshot(User $manager, int $dishId, int $ingredientId): array
    {
        $table = new RestaurantTable(1, 4);
        $this->save($table);
        $ids = self::getContainer()->get(BusinessTransaction::class)->run($manager, Capability::Orders, function (User $fresh) use ($table, $dishId, $ingredientId): array {
            $locks = self::getContainer()->get(EntityLock::class);
            $dish = $locks->get(Dish::class, $dishId);
            $order = new CustomerOrder('COST-HISTORY', $locks->get(RestaurantTable::class, $table->getId()), $fresh, OrderStatus::Confirmed);
            $item = new OrderItem($order, $dish, $dish->name, 1, $dish->sellingPrice, '0.00000000', OrderItemStatus::Pending);
            $ingredient = $locks->get(Ingredient::class, $ingredientId);
            $requirement = new OrderIngredient($item, $ingredient, '10.000', $ingredient->unitCost);
            $this->save($order, $item, $requirement);
            self::getContainer()->get(StockService::class)->reserve([$requirement]);
            $item->status = OrderItemStatus::Ready;

            return [$order->getId(), $item->getId(), $requirement->getId()];
        });
        self::getContainer()->get(BusinessTransaction::class)->run($manager, Capability::Serve, function () use ($ids): void {
            $locks = self::getContainer()->get(EntityLock::class);
            $order = $locks->get(CustomerOrder::class, $ids[0]);
            $item = $locks->get(OrderItem::class, $ids[1]);
            $requirement = $locks->get(OrderIngredient::class, $ids[2]);
            $total = self::getContainer()->get(StockService::class)->consume([$requirement]);
            $item->unitCost = Decimal::cost($total);
            $item->status = OrderItemStatus::Served;
            $item->servedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $order->status = OrderStatus::Closed;
            $order->closedAt = $item->servedAt;
        });

        return [$ids[1], $ids[2]];
    }

    private function recipes(): RecipeService
    {
        return self::getContainer()->get(RecipeService::class);
    }

    private function prices(): PricingService
    {
        return self::getContainer()->get(PricingService::class);
    }

    private function dishCost(Dish $dish): string
    {
        return $this->db()->fetchOne('SELECT cost FROM dish WHERE id = ?', [$dish->getId()]);
    }

    private function dishPrice(Dish $dish): string
    {
        return $this->db()->fetchOne('SELECT selling_price FROM dish WHERE id = ?', [$dish->getId()]);
    }

    private function unitCost(Ingredient $ingredient): string
    {
        return $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$ingredient->getId()]);
    }
}
