<?php

declare(strict_types=1);

namespace App\Tests\Stock\Integration;

use App\Auth\Entity\User;
use App\Menu\Entity\Dish;
use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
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
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\EntityLock;
use App\Stock\Service\StockService;
use App\Tests\Shared\Support\BusinessTestCase;
use App\Tests\Shared\Support\ConcurrentBusinessOperations;

final class ProductionConcurrencyTest extends BusinessTestCase
{
    use ConcurrentBusinessOperations;

    public function testProductionAndPublicWasteCannotConsumeTheSameLastInputs(): void
    {
        $manager = $this->staff();
        [$raw, $prepared] = $this->stockedPreparation($manager);
        $this->holdBusinessBarrier();
        $results = $this->raceBusinessOperations($this->db(), [
            $this->productionOperation($manager, $prepared),
            $this->wasteOperation($manager, $raw),
        ]);

        $this->assertOneStockWinner($results);
        self::assertSame('0.000', $this->balance($raw));
        self::assertSame('0.000', $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$raw->getId()]));
        if ($results[0]['status'] === 'OK') {
            $this->assertProductionWon($prepared);
            self::assertSame(0, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'WASTE'"));
        } else {
            self::assertSame('0.000', $this->balance($prepared));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM production_batch'));
            self::assertSame(0, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type IN ('PRODUCTION_INPUT', 'PRODUCTION_OUTPUT')"));
            self::assertSame('-10.000', $this->db()->fetchOne("SELECT quantity FROM stock_movement WHERE type = 'WASTE'"));
        }
        $this->assertLedgerAndReservations();
    }

    public function testProductionAndOrderReservationCannotPromiseTheSameLastInputs(): void
    {
        $manager = $this->staff();
        [$raw, $prepared] = $this->stockedPreparation($manager);
        [$table, $dish] = $this->tableAndDish($manager, $raw);
        $this->holdBusinessBarrier();
        $results = $this->raceBusinessOperations($this->db(), [
            $this->productionOperation($manager, $prepared),
            [
                'operation' => 'reserve_stock',
                'actor' => $manager->getId(),
                'table' => $table->getId(),
                'dish' => $dish->getId(),
                'quantities' => [$raw->getId() => '10.000'],
            ],
        ]);

        $this->assertOneStockWinner($results);
        if ($results[0]['status'] === 'OK') {
            $this->assertProductionWon($prepared);
            self::assertSame('0.000', $this->balance($raw));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM customer_order'));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM order_item'));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM order_ingredient'));
        } else {
            self::assertSame('10.000', $this->balance($raw));
            self::assertSame('10.000', $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$raw->getId()]));
            self::assertSame('0.000', $this->balance($prepared));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM production_batch'));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM customer_order'));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM order_ingredient'));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        }
        self::assertFalse($this->db()->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$dish->getId()]));
        $this->assertLedgerAndReservations();
    }

    public function testExistingReservationProtectsInputsFromConcurrentProductionAndWaste(): void
    {
        $manager = $this->staff();
        [$raw, $prepared] = $this->stockedPreparation($manager);
        [$table, $dish] = $this->tableAndDish($manager, $raw);
        $this->reserveInputs($manager, $table->getId(), $dish->getId(), $raw->getId());
        $this->holdBusinessBarrier();
        $results = $this->raceBusinessOperations($this->db(), [
            $this->productionOperation($manager, $prepared),
            $this->wasteOperation($manager, $raw),
        ]);

        self::assertSame(['REJECTED', 'REJECTED'], array_column($results, 'status'));
        foreach ($results as $result) {
            self::assertStringContainsString('stock', strtolower($result['message']));
        }
        self::assertSame('10.000', $this->balance($raw));
        self::assertSame('10.000', $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$raw->getId()]));
        self::assertSame('0.000', $this->balance($prepared));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM production_batch'));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM order_ingredient'));
        $this->assertLedgerAndReservations();
    }

    /** @return array{Ingredient, Ingredient} */
    private function stockedPreparation(User $manager): array
    {
        $raw = new Ingredient('Measured raw input', IngredientType::Raw, Unit::Gram);
        $supplier = new Supplier('Local production supplier');
        $this->save($raw, $supplier);
        $product = new PurchasedProduct($raw, 'Ten gram package', '10.000');
        $this->save($product);
        $purchases = self::getContainer()->get(PurchaseService::class);
        $purchase = $purchases->create($manager, $supplier->getId(), [
            ['productId' => $product->getId(), 'quantity' => '1.000', 'unitPrice' => '1.25'],
        ]);
        $purchases->order($manager, $purchase->getId());
        $purchases->receive($manager, $purchase->getId());
        $prepared = self::getContainer()->get(RecipeService::class)->createIngredient(
            $manager, 'Measured preparation', IngredientType::Prepared, Unit::Gram,
            recipe: 'Combine the direct measured input.', yieldQuantity: '10.000', components: [$raw->getId() => '10.000'],
        );

        return [$raw, $prepared];
    }

    /** @return array{RestaurantTable, Dish} */
    private function tableAndDish(User $manager, Ingredient $raw): array
    {
        $table = new RestaurantTable(1, 4);
        $this->save($table);
        $dish = self::getContainer()->get(RecipeService::class)->createDish(
            $manager, 'Dish sharing production inputs', 'MAIN_COURSE', '65.00',
            recipe: 'Use the same direct raw input.', ingredients: [$raw->getId() => '10.000'], active: true,
        );

        return [$table, $dish];
    }

    private function reserveInputs(User $manager, int $tableId, int $dishId, int $ingredientId): void
    {
        self::getContainer()->get(BusinessTransaction::class)->run($manager, Capability::Orders, function (User $fresh) use ($tableId, $dishId, $ingredientId): void {
            $locks = self::getContainer()->get(EntityLock::class);
            $dish = $locks->get(Dish::class, $dishId);
            $order = new CustomerOrder('EXISTING-RESERVATION', $locks->get(RestaurantTable::class, $tableId), $fresh, OrderStatus::Confirmed);
            $item = new OrderItem($order, $dish, $dish->name, 1, $dish->sellingPrice, '0.00000000', OrderItemStatus::Pending);
            $ingredient = $locks->get(Ingredient::class, $ingredientId);
            $requirement = new OrderIngredient($item, $ingredient, '10.000', $ingredient->unitCost);
            $this->save($order, $item, $requirement);
            self::getContainer()->get(StockService::class)->reserve([$requirement]);
        });
    }

    private function productionOperation(User $manager, Ingredient $prepared): array
    {
        return ['operation' => 'produce_preparation', 'actor' => $manager->getId(), 'ingredient' => $prepared->getId(), 'planned' => '10.000', 'actual' => '8.000'];
    }

    private function wasteOperation(User $manager, Ingredient $raw): array
    {
        return ['operation' => 'declare_waste', 'actor' => $manager->getId(), 'ingredient' => $raw->getId(), 'quantity' => '10.000', 'unit' => 'g'];
    }

    private function holdBusinessBarrier(): void
    {
        $this->db()->beginTransaction();
        $this->db()->executeQuery('SELECT pg_advisory_xact_lock(33705, 1)')->free();
    }

    private function assertOneStockWinner(array $results): void
    {
        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['OK', 'REJECTED'], $statuses);
        $rejected = array_values(array_filter($results, static fn (array $result): bool => $result['status'] === 'REJECTED'));
        self::assertStringContainsString('stock', strtolower($rejected[0]['message']));
    }

    private function assertProductionWon(Ingredient $prepared): void
    {
        self::assertSame('8.000', $this->balance($prepared));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM production_batch'));
        self::assertSame('1.25000000', $this->db()->fetchOne('SELECT total_cost FROM production_batch'));
        self::assertSame('0.15625000', $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$prepared->getId()]));
        self::assertSame(2, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type IN ('PRODUCTION_INPUT', 'PRODUCTION_OUTPUT')"));
        self::assertSame('-10.000', $this->db()->fetchOne("SELECT quantity FROM stock_movement WHERE type = 'PRODUCTION_INPUT'"));
        self::assertSame('8.000', $this->db()->fetchOne("SELECT quantity FROM stock_movement WHERE type = 'PRODUCTION_OUTPUT'"));
    }

    private function balance(Ingredient $ingredient): string
    {
        return $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]);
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
