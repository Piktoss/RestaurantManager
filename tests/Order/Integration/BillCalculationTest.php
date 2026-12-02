<?php

declare(strict_types=1);

namespace App\Tests\Order\Integration;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Menu\Entity\Ingredient;
use App\Menu\Service\MenuService;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\RestaurantTable;
use App\Order\Enum\BillLineType;
use App\Order\Service\BillCalculator;
use App\Purchasing\Service\PurchaseService;
use App\Purchasing\Service\PurchasingCatalogService;
use App\Shared\Enum\Unit;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\Decimal;
use App\Stock\Entity\StockMovement;
use App\Stock\Enum\StockMovementType;
use App\Stock\Service\WasteService;
use App\Tests\Order\Support\OrderTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class BillCalculationTest extends OrderTestCase
{
    public function testOneMenuAndOneStandaloneDishProduceA215MadBillWithoutChargingChildrenAgain(): void
    {
        $manager = $this->staff();
        $waiter = $this->staff(UserRole::Waiter);
        $raw = $this->stockedIngredient($manager);
        $menu = $this->menu($manager, $raw->getId());
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $group = $this->orders()->addMenu($waiter, $order->orderId, $menu['menuId'], $menu['dishIds'])[0];
        $standalone = $this->orders()->addDish($waiter, $order->orderId, $menu['dishIds'][1]);
        foreach ([...$group->items, $standalone] as $item) {
            $this->fulfill($manager, $waiter, $item->itemId);
        }
        $this->orders()->close($waiter, $order->orderId);
        $customer = $this->bills()->customer($waiter, $order->orderId);
        self::assertSame('215.00', $customer->revenue);
        self::assertSame($order->reference, $customer->reference);
        self::assertNotNull($customer->closedAt);
        self::assertCount(2, $customer->items);
        $menuLine = array_values(array_filter($customer->items, static fn ($line): bool => $line->type === BillLineType::Menu))[0];
        $dishLine = array_values(array_filter($customer->items, static fn ($line): bool => $line->type === BillLineType::Dish))[0];
        self::assertSame($group->orderedMenuId, $menuLine->sourceId);
        self::assertSame('150.00', $menuLine->unitPrice);
        self::assertSame('150.00', $menuLine->lineTotal);
        self::assertSame(1, $menuLine->quantity);
        self::assertSame(['Dish STARTER', 'Dish MAIN_COURSE', 'Dish DESSERT'], array_column($menuLine->selections, 'dishName'));
        self::assertSame($standalone->itemId, $dishLine->sourceId);
        self::assertSame('65.00', $dishLine->lineTotal);
        self::assertSame([], $dishLine->selections);
        $financial = $this->bills()->financial($manager, $order->orderId);
        self::assertSame('0.40', $financial->soldFoodCost);
        self::assertSame('214.60', $financial->grossFoodMargin);
        self::assertSame('99.8140', $financial->grossFoodMarginPercent);
        self::assertSame(0, Decimal::compare('0.4', $financial->exactSoldFoodCost));
        self::assertEquals($customer, $financial->bill);
        self::assertTrue((new \ReflectionClass($customer))->isReadOnly());
        self::assertTrue((new \ReflectionClass($financial))->isReadOnly());
        $this->assertLedgerAndReservations();
    }

    public function testCancelledStandaloneLinesAndMenusAreExcludedAndKitchenWasteIsSeparate(): void
    {
        $manager = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $waiter = $this->staff(UserRole::Waiter);
        $raw = $this->stockedIngredient($manager);
        $menu = $this->menu($manager, $raw->getId());
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $served = $this->orders()->addDish($waiter, $order->orderId, $menu['dishIds'][1]);
        $pending = $this->orders()->addDish($waiter, $order->orderId, $menu['dishIds'][1], 2);
        $used = $this->orders()->addDish($waiter, $order->orderId, $menu['dishIds'][1], 2);
        $group = $this->orders()->addMenu($waiter, $order->orderId, $menu['menuId'], $menu['dishIds'])[0];
        $this->workflow()->cancelItem($waiter, $pending->itemId);
        $this->workflow()->start($chef, $used->itemId);
        $this->workflow()->cancelItem($chef, $used->itemId, true, 'Already used inputs.');
        $this->workflow()->start($chef, $group->items[0]->itemId);
        $this->workflow()->cancelMenu($chef, $group->orderedMenuId, [$group->items[0]->itemId => true], 'Cancelled composed menu.');
        $this->fulfill($chef, $waiter, $served->itemId);
        $this->orders()->close($waiter, $order->orderId);
        $customer = $this->bills()->customer($waiter, $order->orderId);
        self::assertCount(1, $customer->items);
        self::assertSame('65.00', $customer->revenue);
        self::assertSame($served->itemId, $customer->items[0]->sourceId);
        $financial = $this->bills()->financial($manager, $order->orderId);
        self::assertSame('0.10', $financial->soldFoodCost);
        self::assertSame('64.90', $financial->grossFoodMargin);
        self::assertSame('0.30000000', $this->db()->fetchOne("SELECT sum(-quantity * unit_cost_snapshot)::numeric(20,8)::text FROM stock_movement WHERE type = 'WASTE'"));
        $this->assertLedgerAndReservations();
    }

    public function testFinalizedBillsRemainIdenticalAfterPurchasesRecipesPricesMenuChangesAndWaste(): void
    {
        $manager = $this->staff();
        $waiter = $this->staff(UserRole::Waiter);
        $raw = $this->stockedIngredient($manager);
        $menu = $this->menu($manager, $raw->getId());
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $group = $this->orders()->addMenu($waiter, $order->orderId, $menu['menuId'], $menu['dishIds'])[0];
        $standalone = $this->orders()->addDish($waiter, $order->orderId, $menu['dishIds'][1]);
        foreach ([...$group->items, $standalone] as $item) {
            $this->fulfill($manager, $waiter, $item->itemId);
        }
        $this->orders()->close($waiter, $order->orderId);
        $before = $this->bills()->financial($manager, $order->orderId);
        $catalog = self::getContainer()->get(PurchasingCatalogService::class);
        $supplier = $catalog->saveSupplier($manager, null, 'New supplier');
        $product = $catalog->saveProduct($manager, null, $raw->getId(), 'New expensive product', '1000', Unit::Gram);
        $purchases = self::getContainer()->get(PurchaseService::class);
        $purchase = $purchases->create($manager, $supplier->getId(), [['productId' => $product->getId(), 'quantity' => '1', 'unitPrice' => '100']]);
        $purchases->order($manager, $purchase->getId());
        $purchases->receive($manager, $purchase->getId());
        self::getContainer()->get(MenuService::class)->update($manager, $menu['menuId'], 'New expensive menu', '999', [], false);
        $this->recipes()->setDishRecipe($manager, $menu['dishIds'][1], 'Changed current recipe.', [$raw->getId() => '99']);
        $this->recipes()->updateDish($manager, $menu['dishIds'][1], 'Renamed current dish', 'MAIN_COURSE');
        $this->pricing()->setManualPrice($manager, $menu['dishIds'][1], '999');
        $this->recipes()->setDishActive($manager, $menu['dishIds'][1], false);
        $this->recipes()->updateIngredient($manager, $raw->getId(), 'Inactive current ingredient', '0', false);
        self::getContainer()->get(WasteService::class)->declare($manager, $raw->getId(), '1', Unit::Gram, 'Later service waste.');
        $after = $this->bills()->financial($manager, $order->orderId);
        self::assertEquals($before, $after);
        self::assertSame('215.00', $after->bill->revenue);
        self::assertSame('0.40', $after->soldFoodCost);
        self::assertSame('0.01000000', $this->db()->fetchOne("SELECT min(unit_cost_snapshot)::text FROM stock_movement WHERE type = 'SERVING'"));
        $this->assertLedgerAndReservations();
    }

    public function testSoldFoodCostUsesExactMovementProductsInsteadOfRoundedPerPortionCache(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager, '2000', '10.01');
        $dish = $this->dish($manager, $raw->getId(), '0.333');
        $order = $this->orders()->open($manager, $this->table()->getId());
        $item = $this->orders()->addDish($manager, $order->orderId, $dish->getId(), 3);
        $this->fulfill($manager, $manager, $item->itemId);
        $this->orders()->close($manager, $order->orderId);
        self::assertSame('0.00166667', $this->db()->fetchOne('SELECT unit_cost FROM order_item WHERE id = ?', [$item->itemId]));
        self::assertSame('0.01', $this->db()->fetchOne('SELECT round(unit_cost * quantity, 2)::text FROM order_item WHERE id = ?', [$item->itemId]));
        $bill = $this->bills()->financial($manager, $order->orderId);
        self::assertSame(0, Decimal::compare('0.004999995', $bill->exactSoldFoodCost));
        self::assertSame('0.00', $bill->soldFoodCost);
        self::assertSame('195.00', $bill->grossFoodMargin);
        self::assertSame('1999.001', $this->balance($raw->getId()));
        $this->assertLedgerAndReservations();
    }

    #[DataProvider('zeroAndLossPrices')]
    public function testZeroRevenueAndNegativeFoodMarginAreHandledExplicitly(string $price, string $revenue, string $margin, ?string $percentage): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId(), price: $price);
        $order = $this->orders()->open($manager, $this->table()->getId());
        $item = $this->orders()->addDish($manager, $order->orderId, $dish->getId());
        $this->fulfill($manager, $manager, $item->itemId);
        $this->orders()->close($manager, $order->orderId);
        $bill = $this->bills()->financial($manager, $order->orderId);
        self::assertSame($revenue, $bill->bill->revenue);
        self::assertSame('0.10', $bill->soldFoodCost);
        self::assertSame($margin, $bill->grossFoodMargin);
        self::assertSame($percentage, $bill->grossFoodMarginPercent);
    }

    public static function zeroAndLossPrices(): iterable
    {
        yield ['0', '0.00', '-0.10', null];
        yield ['0.05', '0.05', '-0.05', '-100.0000'];
    }

    public function testBillTotalsCanExceedPerUnitMoneyColumnPrecision(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId(), price: '999999999999999999.99');
        $order = $this->orders()->open($manager, $this->table()->getId());
        $item = $this->orders()->addDish($manager, $order->orderId, $dish->getId(), 2);
        $this->fulfill($manager, $manager, $item->itemId);
        $this->orders()->close($manager, $order->orderId);
        $bill = $this->bills()->financial($manager, $order->orderId);
        self::assertSame('1999999999999999999.98', $bill->bill->revenue);
        self::assertSame('1999999999999999999.98', $bill->bill->items[0]->lineTotal);
        self::assertSame('0.20', $bill->soldFoodCost);
        self::assertSame('1999999999999999999.78', $bill->grossFoodMargin);
    }

    public function testOnlyClosedOrdersWithClosureTimestampHaveFinalizedBills(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $order = $this->orders()->open($manager, $this->table()->getId());
        $item = $this->orders()->addDish($manager, $order->orderId, $dish->getId());
        foreach (['pending', 'served'] as $state) {
            if ($state === 'served') {
                $this->fulfill($manager, $manager, $item->itemId);
            }
            foreach (['customer', 'financial'] as $operation) {
                try {
                    $this->bills()->$operation($manager, $order->orderId);
                    self::fail('An open order cannot be mistaken for a finalized bill.');
                } catch (BusinessRuleViolation) {
                    self::assertSame('CONFIRMED', $this->db()->fetchOne('SELECT status FROM customer_order WHERE id = ?', [$order->orderId]));
                }
            }
        }
        $cancelled = $this->orders()->open($manager, $this->table()->getId());
        $this->orders()->cancel($manager, $cancelled->orderId);
        try {
            $this->bills()->customer($manager, $cancelled->orderId);
            self::fail('A cancelled order has no customer bill.');
        } catch (BusinessRuleViolation) {
            self::assertSame('CANCELLED', $this->db()->fetchOne('SELECT status FROM customer_order WHERE id = ?', [$cancelled->orderId]));
        }
        $this->db()->executeStatement("UPDATE customer_order SET status = 'CLOSED', closed_at = NULL WHERE id = ?", [$order->orderId]);
        $this->expectException(BusinessRuleViolation::class);
        $this->bills()->customer($manager, $order->orderId);
    }

    public function testWaiterReceivesCustomerBillWithoutAnyFinancialCostOrMarginFields(): void
    {
        $manager = $this->staff();
        $waiter = $this->staff(UserRole::Waiter);
        $chef = $this->staff(UserRole::Chef);
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $item = $this->orders()->addDish($waiter, $order->orderId, $dish->getId());
        $this->fulfill($chef, $waiter, $item->itemId);
        $this->orders()->close($waiter, $order->orderId);
        $customer = $this->bills()->customer($waiter, $order->orderId);
        foreach (['soldFoodCost', 'grossFoodMargin', 'grossFoodMarginPercent', 'exactSoldFoodCost'] as $field) {
            self::assertFalse(property_exists($customer, $field));
            self::assertFalse(property_exists($customer->items[0], $field));
        }
        self::assertFalse(property_exists($customer->items[0], 'unitCost'));
        foreach ([[$waiter, 'financial'], [$chef, 'customer'], [$chef, 'financial']] as [$actor, $operation]) {
            try {
                $this->bills()->$operation($actor, $order->orderId);
                self::fail('Financial and customer-facing bill permissions are distinct.');
            } catch (AccessDeniedException) {
                self::assertSame('65.00', $customer->revenue);
            }
        }
    }

    public function testLateConsumptionMovementCannotRewriteAClosedBillsFinancialHistory(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $order = $this->orders()->open($manager, $this->table()->getId());
        $item = $this->orders()->addDish($manager, $order->orderId, $dish->getId());
        $this->fulfill($manager, $manager, $item->itemId);
        $this->orders()->close($manager, $order->orderId);
        $requirementId = (int) $this->db()->fetchOne('SELECT id FROM order_ingredient WHERE order_item_id = ?', [$item->itemId]);
        $this->em()->clear();
        $movement = new StockMovement(
            $this->em()->getReference(Ingredient::class, $raw->getId()),
            $this->em()->getReference(User::class, $manager->getId()),
            StockMovementType::Serving, '-1', '999',
            orderIngredient: $this->em()->find(OrderIngredient::class, $requirementId), reason: 'Late financial rewrite.',
        );
        $this->em()->persist($movement);
        try {
            $this->em()->flush();
            self::fail('Closed bill consumption cannot be extended by a later movement.');
        } catch (BusinessRuleViolation) {
            self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'SERVING'"));
            self::assertSame('990.000', $this->balance($raw->getId()));
        }
    }

    public function testTableNumberOfAClosedBillCannotBeRewrittenWithoutASnapshotField(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $table = $this->table();
        $order = $this->orders()->open($manager, $table->getId());
        $item = $this->orders()->addDish($manager, $order->orderId, $dish->getId());
        $this->fulfill($manager, $manager, $item->itemId);
        $this->orders()->close($manager, $order->orderId);
        $this->em()->clear();
        $this->em()->find(RestaurantTable::class, $table->getId())->number = 999;
        try {
            $this->em()->flush();
            self::fail('Historical bill table numbers must remain stable.');
        } catch (BusinessRuleViolation) {
            self::assertSame($table->number, (int) $this->db()->fetchOne('SELECT number FROM restaurant_table WHERE id = ?', [$table->getId()]));
        }
    }

    private function bills(): BillCalculator
    {
        return self::getContainer()->get(BillCalculator::class);
    }
}
