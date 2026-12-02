<?php

declare(strict_types=1);

namespace App\Tests\Stock\Integration;

use App\Auth\Entity\User;
use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Purchasing\Entity\PurchasedProduct;
use App\Purchasing\Entity\Supplier;
use App\Purchasing\Service\PurchaseService;
use App\Shared\Enum\Unit;
use App\Stock\Entity\Inventory;
use App\Stock\Service\InventoryService;
use App\Tests\Shared\Support\BusinessTestCase;
use App\Tests\Shared\Support\ConcurrentBusinessOperations;
use Symfony\Component\Clock\MockClock;

final class InventoryConcurrencyTest extends BusinessTestCase
{
    use ConcurrentBusinessOperations;

    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-02T12:00:00Z');
        self::getContainer()->set('clock', $this->clock);
    }

    public function testConcurrentValidationPostsTheCountedDiscrepancyOnlyOnce(): void
    {
        $manager = $this->staff();
        [$ingredient, $inventory] = $this->countedInventory($manager);
        $operation = $this->validationOperation($manager, $inventory);

        $this->holdBusinessBarrier();
        $results = $this->raceBusinessOperations($this->db(), [$operation, $operation]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['OK', 'REJECTED'], $statuses);
        $rejected = array_values(array_filter($results, static fn (array $result): bool => $result['status'] === 'REJECTED'));
        self::assertStringContainsString('already validated', strtolower($rejected[0]['message']));
        self::assertSame('VALIDATED', $this->db()->fetchOne('SELECT status FROM inventory WHERE id = ?', [$inventory->getId()]));
        $validatedAt = $this->db()->fetchOne('SELECT validated_at FROM inventory WHERE id = ?', [$inventory->getId()]);
        self::assertIsString($validatedAt);
        self::assertSame('2026-12-02T12:00:04+00:00', (new \DateTimeImmutable($validatedAt))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));
        self::assertSame('8.000', $this->balance($ingredient));
        self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT'"));
        self::assertSame('-2.000', $this->db()->fetchOne("SELECT quantity FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT'"));
        self::assertSame('0.12500000', $this->db()->fetchOne("SELECT unit_cost_snapshot FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT'"));
        self::assertSame(1, (int) $this->db()->fetchOne(
            'SELECT count(*) FROM stock_movement m JOIN inventory_item ii ON ii.id = m.inventory_item_id WHERE ii.inventory_id = ?',
            [$inventory->getId()],
        ));
        $this->assertUnchangedCountSnapshots($inventory);
        $this->assertReconciledLedger();
    }

    public function testConcurrentWasteEitherFollowsValidatedAdjustmentOrRequiresInventoryRecount(): void
    {
        $manager = $this->staff();
        [$ingredient, $inventory] = $this->countedInventory($manager);

        $this->holdBusinessBarrier();
        $results = $this->raceBusinessOperations($this->db(), [
            $this->validationOperation($manager, $inventory),
            [
                'operation' => 'declare_waste',
                'actor' => $manager->getId(),
                'ingredient' => $ingredient->getId(),
                'quantity' => '2.000',
                'unit' => 'g',
                'time' => '2026-12-02T12:00:04Z',
            ],
        ]);

        self::assertSame('OK', $results[1]['status']);
        if ($results[0]['status'] === 'OK') {
            self::assertSame('VALIDATED', $this->db()->fetchOne('SELECT status FROM inventory WHERE id = ?', [$inventory->getId()]));
            self::assertNotNull($this->db()->fetchOne('SELECT validated_at FROM inventory WHERE id = ?', [$inventory->getId()]));
            self::assertSame('6.000', $this->balance($ingredient));
            self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT'"));
            self::assertSame('-2.000', $this->db()->fetchOne("SELECT quantity FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT'"));
        } else {
            self::assertSame('REJECTED', $results[0]['status']);
            self::assertStringContainsString('recount', strtolower($results[0]['message']));
            self::assertSame('DRAFT', $this->db()->fetchOne('SELECT status FROM inventory WHERE id = ?', [$inventory->getId()]));
            self::assertNull($this->db()->fetchOne('SELECT validated_at FROM inventory WHERE id = ?', [$inventory->getId()]));
            self::assertSame('8.000', $this->balance($ingredient));
            self::assertSame(0, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT'"));
        }
        self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'WASTE'"));
        self::assertSame('-2.000', $this->db()->fetchOne("SELECT quantity FROM stock_movement WHERE type = 'WASTE'"));
        $this->assertUnchangedCountSnapshots($inventory);
        $this->assertReconciledLedger();
    }

    /** @return array{Ingredient, Inventory} */
    private function countedInventory(User $manager): array
    {
        $ingredient = new Ingredient('Inventory concurrency ingredient', IngredientType::Raw, Unit::Gram);
        $supplier = new Supplier('Inventory concurrency supplier');
        $this->save($ingredient, $supplier);
        $product = new PurchasedProduct($ingredient, 'Ten gram inventory package', '10.000');
        $this->save($product);
        $purchases = self::getContainer()->get(PurchaseService::class);
        $purchase = $purchases->create($manager, $supplier->getId(), [
            ['productId' => $product->getId(), 'quantity' => '1.000', 'unitPrice' => '1.25'],
        ]);
        $purchases->order($manager, $purchase->getId());
        $purchases->receive($manager, $purchase->getId());
        $this->clock->modify('+2 seconds');
        $inventories = self::getContainer()->get(InventoryService::class);
        $inventory = $inventories->create($manager, [$ingredient->getId()]);
        $inventories->count($manager, $inventory->getId(), $ingredient->getId(), '8.000');

        return [$ingredient, $inventory];
    }

    private function validationOperation(User $manager, Inventory $inventory): array
    {
        return [
            'operation' => 'validate_inventory',
            'actor' => $manager->getId(),
            'inventory' => $inventory->getId(),
            'time' => '2026-12-02T12:00:04Z',
        ];
    }

    private function holdBusinessBarrier(): void
    {
        $this->db()->beginTransaction();
        $this->db()->executeQuery('SELECT pg_advisory_xact_lock(33705, 1)')->free();
    }

    private function balance(Ingredient $ingredient): string
    {
        return $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]);
    }

    private function assertUnchangedCountSnapshots(Inventory $inventory): void
    {
        self::assertSame('10.000', $this->db()->fetchOne('SELECT expected_quantity FROM inventory_item WHERE inventory_id = ?', [$inventory->getId()]));
        self::assertSame('8.000', $this->db()->fetchOne('SELECT counted_quantity FROM inventory_item WHERE inventory_id = ?', [$inventory->getId()]));
    }

    private function assertReconciledLedger(): void
    {
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT i.id FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id
            GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0)
                OR i.stock_quantity < 0 OR i.reserved_quantity <> 0
            SQL));
    }
}
