<?php

declare(strict_types=1);

namespace App\Tests\Order\Integration;

use App\Auth\Entity\User;
use App\Menu\Entity\Dish;
use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Menu\Service\RecipeService;
use App\Order\Entity\RestaurantTable;
use App\Order\Service\OrderItemWorkflow;
use App\Order\Service\OrderService;
use App\Purchasing\Entity\PurchasedProduct;
use App\Purchasing\Entity\Supplier;
use App\Purchasing\Service\PurchaseService;
use App\Shared\Enum\Unit;
use App\Tests\Shared\Support\BusinessTestCase;
use App\Tests\Shared\Support\ConcurrentBusinessOperations;
use Symfony\Component\Clock\MockClock;

final class OrderConcurrencyTest extends BusinessTestCase
{
    use ConcurrentBusinessOperations;

    protected function setUp(): void
    {
        parent::setUp();
        self::getContainer()->set('clock', new MockClock('2026-12-02T12:00:00Z'));
    }

    public function testConcurrentOpeningCreatesOnlyOneSessionForATable(): void
    {
        $manager = $this->staff();
        $table = $this->table(1);
        $operation = ['operation' => 'open_order', 'actor' => $manager->getId(), 'table' => $table->getId()];

        $this->holdBusinessBarrier();
        $results = $this->raceBusinessOperations($this->db(), [$operation, $operation]);

        $this->assertOneSuccess($results);
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM customer_order'));
        self::assertSame(1, (int) $this->db()->fetchOne(
            "SELECT count(*) FROM customer_order WHERE table_id = ? AND status IN ('DRAFT', 'CONFIRMED') AND waiter_id = ? AND closed_at IS NULL",
            [$table->getId(), $manager->getId()],
        ));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM order_item'));
    }

    public function testDifferentOrdersCompetingForTheLastPortionCannotOversellItsIngredients(): void
    {
        $manager = $this->staff();
        [$ingredient, $dish] = $this->stockedDish($manager, '10.000', '1.25');
        $first = $this->orders()->open($manager, $this->table(1)->getId());
        $second = $this->orders()->open($manager, $this->table(2)->getId());

        $this->holdBusinessBarrier();
        $results = $this->raceBusinessOperations($this->db(), [
            ['operation' => 'add_dish', 'actor' => $manager->getId(), 'order' => $first->orderId, 'dish' => $dish->getId(), 'quantity' => 1],
            ['operation' => 'add_dish', 'actor' => $manager->getId(), 'order' => $second->orderId, 'dish' => $dish->getId(), 'quantity' => 1],
        ]);

        $this->assertOneSuccess($results);
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM customer_order'));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM order_item'));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM order_ingredient'));
        self::assertSame('PENDING', $this->db()->fetchOne('SELECT status FROM order_item'));
        self::assertSame('10.000', $this->db()->fetchOne('SELECT quantity FROM order_ingredient'));
        self::assertSame('10.000', $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame('10.000', $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        self::assertFalse($this->db()->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$dish->getId()]));
        $this->assertLedgerAndReservations();
    }

    public function testConcurrentServingDeductsAMultiPortionLineOnlyOnceAndStoresPerPortionCost(): void
    {
        $manager = $this->staff();
        [$ingredient, $dish] = $this->stockedDish($manager, '20.000', '2.50');
        $order = $this->orders()->open($manager, $this->table(1)->getId());
        $item = $this->orders()->addDish($manager, $order->orderId, $dish->getId(), 2);
        $workflow = self::getContainer()->get(OrderItemWorkflow::class);
        $workflow->start($manager, $item->itemId);
        $workflow->ready($manager, $item->itemId);
        self::assertSame('20.000', $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        $operation = [
            'operation' => 'serve_item', 'actor' => $manager->getId(), 'item' => $item->itemId,
            'time' => '2026-12-02T12:00:04Z',
        ];

        $this->holdBusinessBarrier();
        $results = $this->raceBusinessOperations($this->db(), [$operation, $operation]);

        $this->assertOneSuccess($results);
        self::assertSame('SERVED', $this->db()->fetchOne('SELECT status FROM order_item WHERE id = ?', [$item->itemId]));
        self::assertNotNull($this->db()->fetchOne('SELECT served_at FROM order_item WHERE id = ?', [$item->itemId]));
        self::assertSame('1.25000000', $this->db()->fetchOne('SELECT unit_cost FROM order_item WHERE id = ?', [$item->itemId]));
        self::assertSame('65.00', $this->db()->fetchOne('SELECT unit_price FROM order_item WHERE id = ?', [$item->itemId]));
        self::assertSame('0.000', $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame('0.000', $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'SERVING'"));
        self::assertSame('-20.000', $this->db()->fetchOne("SELECT quantity FROM stock_movement WHERE type = 'SERVING'"));
        self::assertSame('0.12500000', $this->db()->fetchOne("SELECT unit_cost_snapshot FROM stock_movement WHERE type = 'SERVING'"));
        self::assertSame('20.000', $this->db()->fetchOne('SELECT quantity FROM order_ingredient'));
        self::assertSame('0.12500000', $this->db()->fetchOne('SELECT unit_cost_snapshot FROM order_ingredient'));
        $this->assertLedgerAndReservations();
    }

    /** @return array{Ingredient, Dish} */
    private function stockedDish(User $manager, string $quantity, string $price): array
    {
        $recipes = self::getContainer()->get(RecipeService::class);
        $ingredient = $recipes->createIngredient($manager, 'Direct order ingredient', IngredientType::Raw, Unit::Gram);
        $supplier = new Supplier('Order concurrency supplier');
        $product = new PurchasedProduct($ingredient, 'Order concurrency package', $quantity);
        $this->save($supplier, $product);
        $purchases = self::getContainer()->get(PurchaseService::class);
        $purchase = $purchases->create($manager, $supplier->getId(), [
            ['productId' => $product->getId(), 'quantity' => '1.000', 'unitPrice' => $price],
        ]);
        $purchases->order($manager, $purchase->getId());
        $purchases->receive($manager, $purchase->getId());
        $dish = $recipes->createDish(
            $manager, 'Direct order dish', 'MAIN_COURSE', '65.00',
            recipe: 'Serve exactly the direct physical ingredient.', ingredients: [$ingredient->getId() => '10.000'], active: true,
        );

        return [$ingredient, $dish];
    }

    private function table(int $number): RestaurantTable
    {
        $table = new RestaurantTable($number, 4);
        $this->save($table);

        return $table;
    }

    private function orders(): OrderService
    {
        return self::getContainer()->get(OrderService::class);
    }

    private function holdBusinessBarrier(): void
    {
        $this->db()->beginTransaction();
        $this->db()->executeQuery('SELECT pg_advisory_xact_lock(33705, 1)')->free();
    }

    private function assertOneSuccess(array $results): void
    {
        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['OK', 'REJECTED'], $statuses);
        $rejected = array_values(array_filter($results, static fn (array $result): bool => $result['status'] === 'REJECTED'));
        self::assertNotSame('', trim($rejected[0]['message']));
    }

    private function assertLedgerAndReservations(): void
    {
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT i.id FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id
            GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0)
                OR i.reserved_quantity < 0 OR i.reserved_quantity > i.stock_quantity
            SQL));
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT i.id FROM ingredient i WHERE i.reserved_quantity <> (
                SELECT coalesce(sum(oi.quantity), 0) FROM order_ingredient oi
                JOIN order_item item ON item.id = oi.order_item_id
                WHERE oi.ingredient_id = i.id AND item.status IN ('PENDING', 'PREPARING', 'READY')
            )
            SQL));
    }
}
