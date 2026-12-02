<?php

declare(strict_types=1);

namespace App\Tests\Stock\Integration;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Menu\Entity\Dish;
use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Menu\Enum\PricingMode;
use App\Menu\Service\RecipeService;
use App\Order\Entity\CustomerOrder;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\OrderItem;
use App\Order\Entity\RestaurantTable;
use App\Order\Enum\OrderItemStatus;
use App\Order\Enum\OrderStatus;
use App\Purchasing\Service\PurchaseService;
use App\Purchasing\Service\PurchasingCatalogService;
use App\Shared\Enum\Capability;
use App\Shared\Enum\Unit;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\EntityLock;
use App\Stock\Entity\ProductionBatch;
use App\Stock\Enum\StockMovementType;
use App\Stock\Service\ProductionService;
use App\Stock\Service\StockService;
use App\Stock\Service\WasteService;
use App\Tests\Shared\Support\BusinessTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class ProductionManagementTest extends BusinessTestCase
{
    public function testPreviewIsReadOnlyAndContainsScaledRequirementsAndUnreservedAvailability(): void
    {
        $manager = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $raw = $this->receivedRaw($manager, '1000', '10');
        $prepared = $this->prepared($manager, [$raw->getId() => '1000']);
        $before = $this->db()->fetchAllAssociative('SELECT ingredient_id, quantity FROM stock_movement ORDER BY id');
        $preview = $this->production()->preview($chef, $prepared->getId(), '500');
        self::assertSame($prepared->getId(), $preview->ingredientId);
        self::assertSame('500.000', $preview->plannedQuantity);
        self::assertSame([$raw->getId() => '500.000'], $preview->requirements);
        self::assertSame([$raw->getId() => '1000.000'], $preview->availableQuantities);
        self::assertTrue($preview->canProduce);
        self::assertSame($before, $this->db()->fetchAllAssociative('SELECT ingredient_id, quantity FROM stock_movement ORDER BY id'));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM production_batch'));
        self::assertSame('0.000', $this->db()->fetchOne('SELECT sum(reserved_quantity) FROM ingredient'));
        self::assertFalse(property_exists($preview, 'totalCost'));
        self::assertTrue((new \ReflectionClass($preview))->isReadOnly());
    }

    public function testActualOutputAndInputCostAreRecordedAtomicallyForChefWithoutFinancialDisclosure(): void
    {
        $manager = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $raw = $this->receivedRaw($manager, '1000', '10');
        $prepared = $this->prepared($manager, [$raw->getId() => '1000']);
        $receipt = $this->production()->confirm($chef, $prepared->getId(), '1000', '800');
        self::assertSame('1000.000', $receipt->plannedQuantity);
        self::assertSame('800.000', $receipt->producedQuantity);
        self::assertSame($prepared->getId(), $receipt->ingredientId);
        self::assertFalse(property_exists($receipt, 'totalCost'));
        self::assertTrue((new \ReflectionClass($receipt))->isReadOnly());
        self::assertSame('0.000', $this->balance($raw->getId()));
        self::assertSame('800.000', $this->balance($prepared->getId()));
        self::assertSame('0.01250000', $this->cost($prepared->getId()));
        self::assertSame(['total_cost' => '10.00000000', 'prepared_by_id' => $chef->getId()], $this->db()->fetchAssociative('SELECT total_cost, prepared_by_id FROM production_batch WHERE id = ?', [$receipt->batchId]));
        self::assertSame(['PRODUCTION_INPUT' => '-1000.000', 'PRODUCTION_OUTPUT' => '800.000'], $this->db()->fetchAllKeyValue('SELECT type, quantity FROM stock_movement WHERE production_batch_id = ? ORDER BY type', [$receipt->batchId]));
        $this->assertLedger();
    }

    public function testOutputValuationUsesActualYieldAndWeightedAverageExistingPreparedStock(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '2000', '20');
        $prepared = $this->prepared($manager, [$raw->getId() => '1000']);
        $this->production()->confirm($manager, $prepared->getId(), '500', '500');
        self::assertSame('0.01000000', $this->cost($prepared->getId()));
        $this->production()->confirm($manager, $prepared->getId(), '500', '250');
        self::assertSame('1000.000', $this->balance($raw->getId()));
        self::assertSame('750.000', $this->balance($prepared->getId()));
        self::assertSame('0.01333333', $this->cost($prepared->getId()));
        self::assertSame(['0.01000000', '0.02000000'], $this->db()->fetchFirstColumn("SELECT unit_cost_snapshot FROM stock_movement WHERE type = 'PRODUCTION_OUTPUT' ORDER BY id"));
        $this->assertLedger();
    }

    public function testNestedProductionConsumesOnlyPhysicallyStockedDirectPreparedComponent(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $base = $this->prepared($manager, [$raw->getId() => '1000'], 'Base');
        $this->production()->confirm($manager, $base->getId(), '500', '500');
        $nested = $this->prepared($manager, [$base->getId() => '300'], 'Nested', '300');
        $receipt = $this->production()->confirm($manager, $nested->getId(), '300', '250');
        self::assertSame('500.000', $this->balance($raw->getId()));
        self::assertSame('200.000', $this->balance($base->getId()));
        self::assertSame('250.000', $this->balance($nested->getId()));
        self::assertSame('0.01200000', $this->cost($nested->getId()));
        self::assertSame([$base->getId()], array_map('intval', $this->db()->fetchFirstColumn("SELECT ingredient_id FROM stock_movement WHERE production_batch_id = ? AND type = 'PRODUCTION_INPUT'", [$receipt->batchId])));
        $this->assertLedger();
    }

    public function testMissingPreparedComponentIsNotAutomaticallyProducedFromAvailableRawStock(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $base = $this->prepared($manager, [$raw->getId() => '1000'], 'Base');
        $nested = $this->prepared($manager, [$base->getId() => '1000'], 'Nested');
        $preview = $this->production()->preview($manager, $nested->getId(), '100');
        self::assertFalse($preview->canProduce);
        try {
            $this->production()->confirm($manager, $nested->getId(), '100', '100');
            self::fail('Nested preparation needs physical direct component stock.');
        } catch (BusinessRuleViolation) {
            self::assertSame('1000.000', $this->balance($raw->getId()));
            self::assertSame('0.000', $this->balance($base->getId()));
            self::assertSame('0.000', $this->balance($nested->getId()));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM production_batch'));
        }
    }

    public function testInsufficientOneOfSeveralComponentsRollsBackTheEntireBatch(): void
    {
        $manager = $this->staff();
        $first = $this->receivedRaw($manager, '100', '1', 'First');
        $second = $this->receivedRaw($manager, '10', '1', 'Second');
        $prepared = $this->prepared($manager, [$first->getId() => '100', $second->getId() => '20']);
        $before = (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement');
        try {
            $this->production()->confirm($manager, $prepared->getId(), '1000', '1000');
            self::fail('A batch cannot partly consume its ingredients.');
        } catch (BusinessRuleViolation) {
            self::assertSame('100.000', $this->balance($first->getId()));
            self::assertSame('10.000', $this->balance($second->getId()));
            self::assertSame('0.000', $this->balance($prepared->getId()));
            self::assertSame($before, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM production_batch'));
        }
    }

    public function testPositiveInputValueThatCannotFitBatchCostPrecisionRollsBack(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000000', '0.01');
        $prepared = $this->prepared($manager, [$raw->getId() => '0.001'], 'Tiny batch', '0.001');
        try {
            $this->production()->confirm($manager, $prepared->getId(), '0.001', '0.001');
            self::fail('Positive batch value cannot disappear in its financial snapshot.');
        } catch (BusinessRuleViolation) {
            self::assertSame('1000000.000', $this->balance($raw->getId()));
            self::assertSame('0.000', $this->balance($prepared->getId()));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM production_batch'));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        }
    }

    public function testIdenticalNewConfirmationsAreLegitimateSeparatePhysicalBatches(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $prepared = $this->prepared($manager, [$raw->getId() => '1000']);
        $first = $this->production()->confirm($manager, $prepared->getId(), '100', '100');
        $second = $this->production()->confirm($manager, $prepared->getId(), '100', '100');
        self::assertNotSame($first->batchId, $second->batchId);
        self::assertSame('800.000', $this->balance($raw->getId()));
        self::assertSame('200.000', $this->balance($prepared->getId()));
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM production_batch'));
    }

    public function testCommittedBatchCannotPostItsOutputAgain(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $prepared = $this->prepared($manager, [$raw->getId() => '1000']);
        $receipt = $this->production()->confirm($manager, $prepared->getId(), '100', '100');
        try {
            self::getContainer()->get(BusinessTransaction::class)->run($manager, Capability::Production, function () use ($receipt, $prepared): void {
                $locks = self::getContainer()->get(EntityLock::class);
                $batch = $locks->get(ProductionBatch::class, $receipt->batchId);
                self::getContainer()->get(StockService::class)->increase($locks->get(Ingredient::class, $prepared->getId()), '100', '1', StockMovementType::ProductionOutput, $batch, 'Duplicate output.');
            });
            self::fail('A committed physical batch cannot post twice.');
        } catch (BusinessRuleViolation) {
            self::assertSame('100.000', $this->balance($prepared->getId()));
            self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE production_batch_id = ? AND type = 'PRODUCTION_OUTPUT'", [$receipt->batchId]));
        }
    }

    public function testCompletedBatchCannotAcquireLateInputsFromAnotherIngredient(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $other = $this->receivedRaw($manager, '500', '5', 'Other');
        $prepared = $this->prepared($manager, [$raw->getId() => '1000']);
        $receipt = $this->production()->confirm($manager, $prepared->getId(), '100', '100');
        $before = (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement');
        try {
            self::getContainer()->get(BusinessTransaction::class)->run($manager, Capability::Production, function () use ($receipt, $other): void {
                $locks = self::getContainer()->get(EntityLock::class);
                $batch = $locks->get(ProductionBatch::class, $receipt->batchId);
                self::getContainer()->get(StockService::class)->decrease($locks->get(Ingredient::class, $other->getId()), '1', StockMovementType::ProductionInput, $batch, 'Late unrecorded input.');
            });
            self::fail('Completed batch inputs cannot be extended after its historical output valuation.');
        } catch (BusinessRuleViolation) {
            self::assertSame('500.000', $this->balance($other->getId()));
            self::assertSame('100.000', $this->balance($prepared->getId()));
            self::assertSame($before, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
            self::assertSame('1.00000000', $this->db()->fetchOne('SELECT total_cost FROM production_batch WHERE id = ?', [$receipt->batchId]));
        }
    }

    #[DataProvider('batchMutations')]
    public function testCommittedProductionBatchCostAndYieldAreImmutable(string $mutation): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $prepared = $this->prepared($manager, [$raw->getId() => '1000']);
        $receipt = $this->production()->confirm($manager, $prepared->getId(), '100', '100');
        $this->em()->clear();
        $batch = $this->em()->find(ProductionBatch::class, $receipt->batchId);
        if ($mutation === 'delete') {
            $this->em()->remove($batch);
        } elseif ($mutation === 'cost') {
            $batch->totalCost = '999';
        } else {
            $batch->producedQuantity = '999';
        }
        $this->expectException(BusinessRuleViolation::class);
        $this->em()->flush();
    }

    public static function batchMutations(): iterable
    {
        yield ['cost'];
        yield ['yield'];
        yield ['delete'];
    }

    #[DataProvider('invalidProductionQuantities')]
    public function testPlannedAndActualYieldMustBePositive(string $planned, string $actual): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $prepared = $this->prepared($manager, [$raw->getId() => '1000']);
        $this->expectException(\InvalidArgumentException::class);
        $this->production()->confirm($manager, $prepared->getId(), $planned, $actual);
    }

    public static function invalidProductionQuantities(): iterable
    {
        yield ['0', '1'];
        yield ['-1', '1'];
        yield ['1', '0'];
        yield ['1', '-1'];
        yield ['1', '0.0001'];
    }

    public function testRawIngredientCannotBeProducedAsAPreparation(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $this->expectException(BusinessRuleViolation::class);
        $this->production()->confirm($manager, $raw->getId(), '100', '100');
    }

    public function testPreparedWasteOfTwoHundredMillilitresDoesNotConsumeTomatoesAgain(): void
    {
        $manager = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $raw = $this->receivedRaw($manager, '2000', '20', 'Tomates');
        $prepared = $this->prepared($manager, [$raw->getId() => '1000'], 'Sauce tomate');
        $this->production()->confirm($chef, $prepared->getId(), '1000', '1000');
        $movementId = $this->waste()->declare($chef, $prepared->getId(), '200', Unit::Millilitre, 'Sauce renversée.');
        self::assertSame('1000.000', $this->balance($raw->getId()));
        self::assertSame('800.000', $this->balance($prepared->getId()));
        self::assertSame(['type' => 'WASTE', 'quantity' => '-200.000', 'unit_cost_snapshot' => '0.01000000', 'created_by_id' => $chef->getId(), 'reason' => 'Sauce renversée.'], $this->db()->fetchAssociative('SELECT type, quantity, unit_cost_snapshot, created_by_id, reason FROM stock_movement WHERE id = ?', [$movementId]));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement WHERE ingredient_id = ? AND quantity < 0', [$raw->getId()]));
        $this->assertLedger();
    }

    public function testRawWasteConvertsKilogramsAndKeepsItsExistingUnitCost(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $id = $this->waste()->declare($manager, $raw->getId(), '0.2', 'kg', 'Parage perdu.');
        self::assertSame('800.000', $this->balance($raw->getId()));
        self::assertSame('0.01000000', $this->cost($raw->getId()));
        self::assertSame('-200.000', $this->db()->fetchOne('SELECT quantity FROM stock_movement WHERE id = ?', [$id]));
    }

    public function testProductionPreviewAndWasteRespectOutstandingOrderReservations(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $prepared = $this->prepared($manager, [$raw->getId() => '1000']);
        $this->reserve($manager, $raw->getId(), '800');
        $preview = $this->production()->preview($manager, $prepared->getId(), '300');
        self::assertSame([$raw->getId() => '200.000'], $preview->availableQuantities);
        self::assertFalse($preview->canProduce);
        foreach (['produce', 'waste'] as $operation) {
            try {
                $operation === 'produce'
                    ? $this->production()->confirm($manager, $prepared->getId(), '300', '300')
                    : $this->waste()->declare($manager, $raw->getId(), '300', Unit::Gram, 'Reserved shortage.');
                self::fail('Kitchen operations cannot consume outstanding order reservations.');
            } catch (BusinessRuleViolation) {
                self::assertSame('1000.000', $this->balance($raw->getId()));
                self::assertSame('800.000', $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$raw->getId()]));
            }
        }
    }

    #[DataProvider('invalidWaste')]
    public function testWasteRequiresPositiveCompatibleQuantityAndReason(string $quantity, Unit|string $unit, string $reason): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        try {
            $this->waste()->declare($manager, $raw->getId(), $quantity, $unit, $reason);
            self::fail('Invalid waste cannot change physical stock.');
        } catch (BusinessRuleViolation|\InvalidArgumentException) {
            self::assertSame('1000.000', $this->balance($raw->getId()));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        }
    }

    public static function invalidWaste(): iterable
    {
        yield ['0', 'g', 'Reason'];
        yield ['-1', 'g', 'Reason'];
        yield ['1', 'ml', 'Reason'];
        yield ['1', 'g', ''];
        yield ['1', 'g', '  '];
    }

    public function testWaiterCannotPreviewProduceOrDeclareKitchenWaste(): void
    {
        $waiter = $this->staff(UserRole::Waiter);
        foreach (['preview', 'confirm', 'waste'] as $operation) {
            try {
                match ($operation) {
                    'preview' => $this->production()->preview($waiter, 1, '1'),
                    'confirm' => $this->production()->confirm($waiter, 1, '1', '1'),
                    'waste' => $this->waste()->declare($waiter, 1, '1', Unit::Gram, 'Forbidden'),
                };
                self::fail('A waiter has no kitchen stock permission.');
            } catch (AccessDeniedException) {
                self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
            }
        }
    }

    private function receivedRaw(User $manager, string $quantity, string $price, string $name = 'Raw'): Ingredient
    {
        $raw = $this->recipes()->createIngredient($manager, $name, IngredientType::Raw, Unit::Gram);
        $catalog = self::getContainer()->get(PurchasingCatalogService::class);
        $supplier = $catalog->saveSupplier($manager, null, 'Supplier');
        $product = $catalog->saveProduct($manager, null, $raw->getId(), 'Product', $quantity, Unit::Gram);
        $purchases = self::getContainer()->get(PurchaseService::class);
        $purchase = $purchases->create($manager, $supplier->getId(), [['productId' => $product->getId(), 'quantity' => '1', 'unitPrice' => $price]]);
        $purchases->order($manager, $purchase->getId());
        $purchases->receive($manager, $purchase->getId());

        return $raw;
    }

    private function prepared(User $manager, array $components, string $name = 'Prepared', string $yield = '1000'): Ingredient
    {
        return $this->recipes()->createIngredient($manager, $name, IngredientType::Prepared, Unit::Millilitre, 'Cuire les composants directs.', $yield, $components);
    }

    private function reserve(User $manager, int $ingredientId, string $quantity): void
    {
        self::getContainer()->get(BusinessTransaction::class)->run($manager, Capability::Orders, function (User $fresh) use ($ingredientId, $quantity): void {
            $ingredient = self::getContainer()->get(EntityLock::class)->get(Ingredient::class, $ingredientId);
            $table = new RestaurantTable(1, 4);
            $dish = new Dish('Reserved dish', 'STARTER', '1', '0', PricingMode::Manual);
            $order = new CustomerOrder('RESERVED', $table, $fresh, OrderStatus::Confirmed);
            $item = new OrderItem($order, $dish, 'Reserved dish', 1, '1', '0', OrderItemStatus::Pending);
            $line = new OrderIngredient($item, $ingredient, $quantity, '0');
            $this->save($table, $dish, $order, $item, $line);
            self::getContainer()->get(StockService::class)->reserve([$line]);
        });
    }

    private function recipes(): RecipeService
    {
        return self::getContainer()->get(RecipeService::class);
    }

    private function production(): ProductionService
    {
        return self::getContainer()->get(ProductionService::class);
    }

    private function waste(): WasteService
    {
        return self::getContainer()->get(WasteService::class);
    }

    private function balance(int $id): string
    {
        return $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$id]);
    }

    private function cost(int $id): string
    {
        return $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$id]);
    }

    private function assertLedger(): void
    {
        self::assertSame([], $this->db()->fetchAllAssociative('SELECT i.id FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0) OR i.stock_quantity < i.reserved_quantity OR i.reserved_quantity < 0'));
    }
}
