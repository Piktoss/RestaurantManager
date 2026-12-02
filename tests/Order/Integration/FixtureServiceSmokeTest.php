<?php

declare(strict_types=1);

namespace App\Tests\Order\Integration;

use App\Auth\Entity\User;
use App\Menu\Service\PricingService;
use App\Order\Enum\BillLineType;
use App\Order\Service\BillCalculator;
use App\Order\Service\OrderItemWorkflow;
use App\Order\Service\OrderService;
use App\Purchasing\Service\PurchaseService;
use App\Shared\Enum\Unit;
use App\Shared\Service\Decimal;
use App\Stock\Service\ProductionService;
use App\Stock\Service\WasteService;
use App\Tests\Shared\Support\BusinessTestCase;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\Purger\ORMPurger;
use Symfony\Component\Clock\MockClock;

final class FixtureServiceSmokeTest extends BusinessTestCase
{
    public function testActualDemonstrationFixturesSupportTheCompleteServiceAndFinancialLifecycle(): void
    {
        // The executor purges data. In addition to BusinessTestCase's opt-in guard,
        // allow only these two explicitly provisioned disposable databases.
        self::assertContains($this->db()->fetchOne('SELECT current_database()'), ['plan04_business_test', 'plan04_clean_test']);
        $loader = self::getContainer()->get('doctrine.fixtures.loader');
        $executor = new ORMExecutor($this->em(), new ORMPurger($this->em()));
        $executor->execute($loader->getFixtures());
        self::assertSame(3, (int) $this->db()->fetchOne('SELECT count(*) FROM app_user'));
        self::assertSame(50, (int) $this->db()->fetchOne('SELECT count(*) FROM ingredient'));
        self::assertSame(20, (int) $this->db()->fetchOne('SELECT count(*) FROM dish'));
        self::assertSame(3, (int) $this->db()->fetchOne('SELECT count(*) FROM menu'));
        self::assertSame(15, (int) $this->db()->fetchOne('SELECT count(*) FROM restaurant_table'));
        $this->assertLedgerReservationsAvailabilityAndCurrentCosts();

        $clock = new MockClock('2026-12-02T12:00:00Z');
        self::getContainer()->set('clock', $clock);
        $manager = $this->actor('manager@restaurant.test');
        $chef = $this->actor('chef@restaurant.test');
        $waiter = $this->actor('waiter@restaurant.test');
        $pricesBefore = $this->db()->fetchAllKeyValue('SELECT id, selling_price FROM dish ORDER BY id');
        $activeBefore = $this->db()->fetchAllKeyValue('SELECT id, is_active FROM dish ORDER BY id');
        $estimates = self::getContainer()->get(PricingService::class)->refreshAllCosts($manager);
        self::assertCount(20, $estimates);
        foreach ($estimates as $estimate) {
            self::assertTrue($estimate->known());
        }

        $tomatoId = $this->id('ingredient', 'Tomate ronde');
        $carrotId = $this->id('ingredient', 'Carotte');
        $sauceId = $this->id('ingredient', 'Sauce tomate maison');
        $pizzaId = $this->id('dish', 'Pizza Margherita');
        $menuId = $this->id('menu', 'Escapade italienne');
        $tomatoBefore = $this->stock($tomatoId);
        $sauceCostBefore = $this->cost($sauceId);
        $carrotBefore = $this->stock($carrotId);
        $productId = (int) $this->db()->fetchOne('SELECT id FROM purchased_product WHERE ingredient_id = ? AND package_quantity = 5000', [$tomatoId]);
        self::assertGreaterThan(0, $productId);
        $supplierId = (int) $this->db()->fetchOne(
            'SELECT p.supplier_id FROM purchase p JOIN purchase_item pi ON pi.purchase_id = p.id WHERE pi.product_id = ? ORDER BY p.id LIMIT 1',
            [$productId],
        );
        self::assertGreaterThan(0, $supplierId);

        $purchases = self::getContainer()->get(PurchaseService::class);
        $purchase = $purchases->create($manager, $supplierId, [
            ['productId' => $productId, 'quantity' => '1.000', 'unitPrice' => '95.00'],
        ]);
        $purchases->order($manager, $purchase->getId());
        self::assertSame($tomatoBefore, $this->stock($tomatoId));
        $purchases->receive($manager, $purchase->getId());
        self::assertSame(Decimal::quantity(Decimal::add($tomatoBefore, '5000')), $this->stock($tomatoId));
        self::assertSame($sauceCostBefore, $this->cost($sauceId));

        $production = self::getContainer()->get(ProductionService::class);
        $production->confirm($chef, $sauceId, '500.000', '450.000');
        $tomatoAfterProduction = $this->stock($tomatoId);
        self::assertSame(Decimal::quantity(Decimal::sub(Decimal::add($tomatoBefore, '5000'), '450')), $tomatoAfterProduction);
        // Sauce consumes stocked bouillon directly; it does not consume its carrots again.
        self::assertSame($carrotBefore, $this->stock($carrotId));

        $orders = self::getContainer()->get(OrderService::class);
        $order = $orders->open($waiter, (int) $this->db()->fetchOne('SELECT id FROM restaurant_table WHERE number = 1'));
        $groups = $orders->addMenu($waiter, $order->orderId, $menuId, [
            $this->id('dish', 'Aubergine gratinée'), $pizzaId, $this->id('dish', 'Fondant au chocolat'),
        ]);
        self::assertCount(1, $groups);
        $standalone = $orders->addDish($waiter, $order->orderId, $pizzaId);
        self::assertGreaterThan(0, (int) $this->db()->fetchOne('SELECT count(*) FROM ingredient WHERE reserved_quantity > 0'));
        $workflow = self::getContainer()->get(OrderItemWorkflow::class);
        foreach ([...$groups[0]->items, $standalone] as $item) {
            $workflow->start($chef, $item->itemId);
            $workflow->ready($chef, $item->itemId);
            $workflow->serve($waiter, $item->itemId);
        }
        self::assertSame($tomatoAfterProduction, $this->stock($tomatoId));
        $clock->modify('+1 minute');
        $orders->close($waiter, $order->orderId);
        $bills = self::getContainer()->get(BillCalculator::class);
        $customer = $bills->customer($waiter, $order->orderId);
        $financial = $bills->financial($manager, $order->orderId);
        self::assertSame('180.00', $customer->revenue);
        self::assertCount(2, $customer->items);
        $menuLines = array_values(array_filter($customer->items, static fn ($line): bool => $line->type === BillLineType::Menu));
        self::assertCount(1, $menuLines);
        self::assertSame('115.00', $menuLines[0]->lineTotal);
        self::assertCount(3, $menuLines[0]->selections);
        self::assertSame(Decimal::nonNegative($this->db()->fetchOne(<<<'SQL'
            SELECT coalesce(sum(-m.quantity * m.unit_cost_snapshot), 0)::text
            FROM stock_movement m JOIN order_ingredient oi ON oi.id = m.order_ingredient_id
            JOIN order_item item ON item.id = oi.order_item_id
            WHERE item.order_id = ? AND item.status = 'SERVED' AND m.type = 'SERVING'
            SQL, [$order->orderId])), $financial->exactSoldFoodCost);
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT oi.id FROM order_ingredient oi JOIN order_item item ON item.id = oi.order_item_id
            LEFT JOIN stock_movement m ON m.order_ingredient_id = oi.id
            WHERE item.order_id = ? GROUP BY oi.id
            HAVING count(m.id) FILTER (WHERE m.type = 'SERVING') <> 1
                OR sum(-m.quantity) FILTER (WHERE m.type = 'SERVING') <> oi.quantity
                OR bool_or(m.unit_cost_snapshot <> oi.unit_cost_snapshot)
            SQL, [$order->orderId]));

        // A later measured yield changes current prepared valuation, while the
        // finalized bill continues to read the actual served movement snapshots.
        $servedSauceCost = $this->cost($sauceId);
        $production->confirm($chef, $sauceId, '500.000', '350.000');
        self::assertNotSame($servedSauceCost, $this->cost($sauceId));
        self::assertEquals($financial, $bills->financial($manager, $order->orderId));
        $sauceBeforeWaste = $this->stock($sauceId);
        $tomatoBeforeWaste = $this->stock($tomatoId);
        $wasteId = self::getContainer()->get(WasteService::class)->declare($chef, $sauceId, '200.000', Unit::Millilitre, 'Fin de service : 200 ml de sauce non réutilisables.');
        self::assertSame(Decimal::quantity(Decimal::sub($sauceBeforeWaste, '200')), $this->stock($sauceId));
        self::assertSame($tomatoBeforeWaste, $this->stock($tomatoId));
        self::assertSame('WASTE', $this->db()->fetchOne('SELECT type FROM stock_movement WHERE id = ?', [$wasteId]));
        self::assertSame('-200.000', $this->db()->fetchOne('SELECT quantity FROM stock_movement WHERE id = ?', [$wasteId]));
        self::assertEquals($financial, $bills->financial($manager, $order->orderId));
        self::assertEquals($customer, $bills->customer($waiter, $order->orderId));
        self::assertSame($pricesBefore, $this->db()->fetchAllKeyValue('SELECT id, selling_price FROM dish ORDER BY id'));
        self::assertSame($activeBefore, $this->db()->fetchAllKeyValue('SELECT id, is_active FROM dish ORDER BY id'));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM ingredient WHERE reserved_quantity <> 0'));
        $this->assertLedgerReservationsAvailabilityAndCurrentCosts();
    }

    private function actor(string $email): User
    {
        $actor = $this->em()->find(User::class, (int) $this->db()->fetchOne('SELECT id FROM app_user WHERE email = ?', [$email]));
        self::assertInstanceOf(User::class, $actor);

        return $actor;
    }

    private function id(string $table, string $name): int
    {
        $id = $this->db()->fetchOne('SELECT id FROM '.$this->db()->getDatabasePlatform()->quoteSingleIdentifier($table).' WHERE name = ?', [$name]);
        self::assertNotFalse($id, 'The deterministic fixture name must exist: '.$name);

        return (int) $id;
    }

    private function stock(int $ingredientId): string
    {
        return $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$ingredientId]);
    }

    private function cost(int $ingredientId): string
    {
        return $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$ingredientId]);
    }

    private function assertLedgerReservationsAvailabilityAndCurrentCosts(): void
    {
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT i.id FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id
            GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0)
                OR i.reserved_quantity < 0 OR i.reserved_quantity > i.stock_quantity
            SQL));
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT i.id FROM ingredient i WHERE i.reserved_quantity <> (
                SELECT coalesce(sum(oi.quantity), 0) FROM order_ingredient oi JOIN order_item item ON item.id = oi.order_item_id
                WHERE oi.ingredient_id = i.id AND item.status IN ('PENDING', 'PREPARING', 'READY')
            )
            SQL));
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT d.id FROM dish d WHERE d.is_available IS DISTINCT FROM (
                EXISTS (SELECT 1 FROM dish_ingredient di WHERE di.dish_id = d.id)
                AND NOT EXISTS (SELECT 1 FROM dish_ingredient di JOIN ingredient i ON i.id = di.ingredient_id
                    WHERE di.dish_id = d.id AND i.stock_quantity - i.reserved_quantity < di.quantity)
            )
            SQL));
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT d.id FROM dish d JOIN dish_ingredient di ON di.dish_id = d.id JOIN ingredient i ON i.id = di.ingredient_id
            GROUP BY d.id HAVING d.cost <> round(sum(di.quantity * i.unit_cost), 8)
            SQL));
    }
}
