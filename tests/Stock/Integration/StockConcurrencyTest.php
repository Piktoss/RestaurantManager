<?php

declare(strict_types=1);

namespace App\Tests\Stock\Integration;

use App\Auth\Entity\User;
use App\Menu\Entity\Dish;
use App\Menu\Entity\DishIngredient;
use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Menu\Enum\PricingMode;
use App\Shared\Enum\Unit;
use App\Stock\Entity\Inventory;
use App\Stock\Entity\InventoryItem;
use App\Stock\Entity\StockMovement;
use App\Stock\Enum\InventoryStatus;
use App\Stock\Enum\StockMovementType;
use App\Tests\Shared\Support\BusinessTestCase;
use App\Tests\Shared\Support\ConcurrentBusinessOperations;

final class StockConcurrencyTest extends BusinessTestCase
{
    use ConcurrentBusinessOperations;

    public function testConcurrentWasteCannotDeductTheSameLastQuantityTwice(): void
    {
        $manager = $this->staff();
        $ingredient = $this->openingStock($manager, 'Last raw quantity', '7.000');
        $operation = [
            'operation' => 'waste_stock',
            'actor' => $manager->getId(),
            'quantities' => [$ingredient->getId() => '7.000'],
        ];

        $this->holdBusinessBarrier();
        $results = $this->raceBusinessOperations($this->db(), [$operation, $operation]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['OK', 'REJECTED'], $statuses);
        $rejected = array_values(array_filter($results, static fn (array $result): bool => $result['status'] === 'REJECTED'));
        self::assertStringContainsString('stock', strtolower($rejected[0]['message']));
        self::assertSame('0.000', $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame('0.000', $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'WASTE'"));
        self::assertSame('-7.000', $this->db()->fetchOne("SELECT quantity FROM stock_movement WHERE type = 'WASTE'"));
        self::assertSame('0.12500000', $this->db()->fetchOne("SELECT unit_cost_snapshot FROM stock_movement WHERE type = 'WASTE'"));
        $this->assertReconciledLedger();
    }

    public function testConcurrentShortagesOnDistinctIngredientsKeepTheirSharedDishUnavailable(): void
    {
        $manager = $this->staff();
        $first = $this->openingStock($manager, 'First direct ingredient', '10.000');
        $second = $this->openingStock($manager, 'Second direct ingredient', '10.000');
        $dish = new Dish('Shared ingredient dish', 'MAIN_COURSE', '65.00', '2.50000000', PricingMode::Manual, recipe: 'Use both direct ingredients.');
        $this->save($dish);
        $this->save(new DishIngredient($dish, $first, '10.000'), new DishIngredient($dish, $second, '10.000'));
        self::assertTrue($this->db()->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$dish->getId()]));

        $this->holdBusinessBarrier();
        $results = $this->raceBusinessOperations($this->db(), [
            ['operation' => 'waste_stock', 'actor' => $manager->getId(), 'quantities' => [$first->getId() => '10.000']],
            ['operation' => 'waste_stock', 'actor' => $manager->getId(), 'quantities' => [$second->getId() => '10.000']],
        ]);

        self::assertSame(['OK', 'OK'], array_column($results, 'status'));
        self::assertFalse($this->db()->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$dish->getId()]));
        self::assertTrue($this->db()->fetchOne('SELECT is_active FROM dish WHERE id = ?', [$dish->getId()]));
        self::assertSame(2, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'WASTE'"));
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM ingredient WHERE stock_quantity = 0 AND reserved_quantity = 0'));
        $this->assertReconciledLedger();
    }

    public function testConcurrentRestocksOnDistinctIngredientsMakeTheirSharedDishesAvailable(): void
    {
        $manager = $this->staff();
        $first = new Ingredient('Empty first ingredient', IngredientType::Raw, Unit::Gram, unitCost: '0.12500000');
        $second = new Ingredient('Empty second ingredient', IngredientType::Raw, Unit::Gram, unitCost: '0.12500000');
        $active = new Dish('Active shared dish', 'MAIN_COURSE', '65.00', '0.25000000', PricingMode::Manual, recipe: 'Use both direct ingredients.');
        $inactive = new Dish('Manager inactive shared dish', 'MAIN_COURSE', '65.00', '0.25000000', PricingMode::Manual, recipe: 'Use both direct ingredients.', isActive: false);
        $this->save($first, $second, $active, $inactive);
        $this->save(
            new DishIngredient($active, $first, '1.000'),
            new DishIngredient($active, $second, '1.000'),
            new DishIngredient($inactive, $first, '1.000'),
            new DishIngredient($inactive, $second, '1.000'),
        );
        $firstInventory = new Inventory($manager, 'RESTOCK-FIRST', InventoryStatus::Draft);
        $secondInventory = new Inventory($manager, 'RESTOCK-SECOND', InventoryStatus::Draft);
        $this->save($firstInventory, $secondInventory);
        $firstLine = new InventoryItem($firstInventory, $first, '0.000', '1.000');
        $secondLine = new InventoryItem($secondInventory, $second, '0.000', '1.000');
        $this->save($firstLine, $secondLine);
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM dish WHERE NOT is_available'));

        $this->holdBusinessBarrier();
        $results = $this->raceBusinessOperations($this->db(), [
            [
                'operation' => 'increase_stock',
                'actor' => $manager->getId(),
                'quantities' => [$first->getId() => '1.000'],
                'inventoryLines' => [$first->getId() => $firstLine->getId()],
            ],
            [
                'operation' => 'increase_stock',
                'actor' => $manager->getId(),
                'quantities' => [$second->getId() => '1.000'],
                'inventoryLines' => [$second->getId() => $secondLine->getId()],
            ],
        ]);

        self::assertSame(['OK', 'OK'], array_column($results, 'status'));
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM dish WHERE is_available'));
        self::assertFalse($this->db()->fetchOne('SELECT is_active FROM dish WHERE id = ?', [$inactive->getId()]));
        self::assertSame(2, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT' AND quantity = 1"));
        self::assertSame(2, (int) $this->db()->fetchOne("SELECT count(*) FROM inventory WHERE status = 'VALIDATED' AND validated_at IS NOT NULL"));
        $this->assertReconciledLedger();
    }

    private function holdBusinessBarrier(): void
    {
        $this->db()->beginTransaction();
        $this->db()->executeQuery('SELECT pg_advisory_xact_lock(33705, 1)')->free();
    }

    private function openingStock(User $manager, string $name, string $quantity): Ingredient
    {
        $ingredient = new Ingredient($name, IngredientType::Raw, Unit::Gram, stockQuantity: $quantity, unitCost: '0.12500000');
        $inventory = new Inventory($manager, 'OPENING-'.str_replace(' ', '-', $name), InventoryStatus::Validated, validatedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $line = new InventoryItem($inventory, $ingredient, '0.000', $quantity);
        $movement = new StockMovement(
            $ingredient,
            $manager,
            StockMovementType::InventoryAdjustment,
            $quantity,
            '0.12500000',
            inventoryItem: $line,
            reason: 'Explicit opening stock for concurrency scenario',
        );
        // Seed the complete historical aggregate atomically; never append a
        // counted line to an already persisted immutable inventory.
        $this->save($ingredient, $inventory, $line, $movement);

        return $ingredient;
    }

    private function assertReconciledLedger(): void
    {
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT i.id FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id
            GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0)
                OR i.stock_quantity < 0 OR i.reserved_quantity < 0 OR i.reserved_quantity > i.stock_quantity
            SQL));
    }
}
