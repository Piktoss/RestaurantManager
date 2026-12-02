<?php

declare(strict_types=1);

namespace App\Tests\Order\Integration;

use App\Auth\Enum\UserRole;
use App\Menu\Enum\IngredientType;
use App\Order\Enum\OrderStatus;
use App\Order\Service\BillCalculator;
use App\Shared\Enum\Unit;
use App\Stock\Service\ProductionService;
use App\Stock\Service\WasteService;
use App\Tests\Order\Support\OrderTestCase;

final class ScenarioTest extends OrderTestCase
{
    public function testPurchaseProductionMenuAndDishServingBillClosureThenEndOfServiceWaste(): void
    {
        $manager = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $waiter = $this->staff(UserRole::Waiter);
        $tomato = $this->stockedIngredient($manager, '10000', '100', 'Tomates');
        $sauce = $this->recipes()->createIngredient($manager, 'Sauce tomate', IngredientType::Prepared, Unit::Millilitre, 'Cuire et mesurer le rendement réel.', '1000', [$tomato->getId() => '1000']);
        self::getContainer()->get(ProductionService::class)->confirm($chef, $sauce->getId(), '2000', '1600');
        self::assertSame('8000.000', $this->balance($tomato->getId()));
        self::assertSame('1600.000', $this->balance($sauce->getId()));
        $menu = $this->menu($manager, $sauce->getId(), '100', '150');
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $group = $this->orders()->addMenu($waiter, $order->orderId, $menu['menuId'], $menu['dishIds'])[0];
        $standalone = $this->orders()->addDish($waiter, $order->orderId, $menu['dishIds'][1]);
        self::assertSame('400.000', $this->reserved($sauce->getId()));
        foreach ([...$group->items, $standalone] as $item) {
            $this->fulfill($chef, $waiter, $item->itemId);
        }
        $closed = $this->orders()->close($waiter, $order->orderId);
        self::assertSame(OrderStatus::Closed, $closed->status);
        self::assertNotNull($closed->closedAt);
        self::assertSame('1200.000', $this->balance($sauce->getId()));
        self::assertSame('0.000', $this->reserved($sauce->getId()));
        self::assertSame('215.00', $this->db()->fetchOne(<<<'SQL'
            SELECT (
                coalesce((SELECT sum(unit_price * quantity) FROM order_item WHERE order_id = ? AND ordered_menu_id IS NULL AND status = 'SERVED'), 0)
                + coalesce((SELECT sum(selling_price) FROM ordered_menu WHERE order_id = ?), 0)
            )::numeric(20,2)::text
            SQL, [$order->orderId, $order->orderId]));
        self::assertSame('5.00000000', $this->db()->fetchOne(<<<'SQL'
            SELECT sum(-m.quantity * m.unit_cost_snapshot)::numeric(20,8)::text
            FROM stock_movement m JOIN order_ingredient oi ON oi.id = m.order_ingredient_id
            JOIN order_item item ON item.id = oi.order_item_id WHERE item.order_id = ? AND m.type = 'SERVING'
            SQL, [$order->orderId]));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM order_ingredient WHERE ingredient_id = ?', [$tomato->getId()]));
        $bills = self::getContainer()->get(BillCalculator::class);
        $customer = $bills->customer($waiter, $order->orderId);
        $financial = $bills->financial($manager, $order->orderId);
        self::assertSame('215.00', $customer->revenue);
        self::assertSame('5.00', $financial->soldFoodCost);
        self::assertSame('210.00', $financial->grossFoodMargin);
        self::assertSame('97.6744', $financial->grossFoodMarginPercent);
        $this->clock->modify('+1 second');
        self::getContainer()->get(WasteService::class)->declare($chef, $sauce->getId(), '200', Unit::Millilitre, 'Fin de service : sauce restante non conservable.');
        self::assertSame('8000.000', $this->balance($tomato->getId()));
        self::assertSame('1000.000', $this->balance($sauce->getId()));
        self::assertSame('2.50000000', $this->db()->fetchOne("SELECT sum(-quantity * unit_cost_snapshot)::numeric(20,8)::text FROM stock_movement WHERE type = 'WASTE'"));
        self::assertSame(['PRODUCTION_INPUT' => 1, 'PRODUCTION_OUTPUT' => 1, 'PURCHASE' => 1, 'SERVING' => 4, 'WASTE' => 1], array_map('intval', $this->db()->fetchAllKeyValue('SELECT type, count(*) FROM stock_movement GROUP BY type ORDER BY type')));
        self::assertEquals($customer, $bills->customer($waiter, $order->orderId));
        self::assertEquals($financial, $bills->financial($manager, $order->orderId));
        $this->assertLedgerAndReservations();
    }
}
