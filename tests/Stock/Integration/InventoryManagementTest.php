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
use App\Stock\Entity\Inventory;
use App\Stock\Entity\InventoryItem;
use App\Stock\Enum\InventoryStatus;
use App\Stock\Service\InventoryService;
use App\Stock\Service\ProductionService;
use App\Stock\Service\StockService;
use App\Stock\Service\WasteService;
use App\Tests\Shared\Support\BusinessTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class InventoryManagementTest extends BusinessTestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-02T08:00:00Z');
        self::getContainer()->set('clock', $this->clock);
    }

    public function testInventoryDistinguishesUncountedNullFromAnActualZeroCount(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $empty = $this->recipes()->createIngredient($manager, 'Never stocked', IngredientType::Raw, Unit::Gram);
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$raw->getId(), $empty->getId()]);
        self::assertSame(InventoryStatus::Draft, $inventory->status);
        self::assertSame([$raw->getId() => null, $empty->getId() => null], $this->inventories()->preview($manager, $inventory->getId()));
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '1000');
        try {
            $this->inventories()->validate($manager, $inventory->getId());
            self::fail('An uncounted line must never be interpreted as zero.');
        } catch (BusinessRuleViolation) {
            self::assertNull($this->db()->fetchOne('SELECT counted_quantity FROM inventory_item WHERE inventory_id = ? AND ingredient_id = ?', [$inventory->getId(), $empty->getId()]));
        }
        $zero = $this->inventories()->count($manager, $inventory->getId(), $empty->getId(), '0');
        self::assertSame('0.000', $zero->countedQuantity);
        self::assertSame('0.000', $this->inventories()->preview($manager, $inventory->getId())[$empty->getId()]);
        self::assertSame(InventoryStatus::Validated, $this->inventories()->validate($manager, $inventory->getId())->status);
    }

    public function testPositiveAndNegativeRawPreparedAdjustmentsPreserveCountSnapshotsAndAuditLinks(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $prepared = $this->recipes()->createIngredient($manager, 'Sauce', IngredientType::Prepared, Unit::Millilitre, 'Cook.', '1000', [$raw->getId() => '1000']);
        self::getContainer()->get(ProductionService::class)->confirm($manager, $prepared->getId(), '500', '500');
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$raw->getId(), $prepared->getId()]);
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '520');
        $this->inventories()->count($manager, $inventory->getId(), $prepared->getId(), '480');
        self::assertSame([$raw->getId() => '20.000', $prepared->getId() => '-20.000'], $this->inventories()->preview($manager, $inventory->getId()));
        $this->clock->modify('+2 seconds');
        $validated = $this->inventories()->validate($manager, $inventory->getId());
        self::assertSame(InventoryStatus::Validated, $validated->status);
        self::assertSame('2026-12-02T08:00:04+00:00', $validated->validatedAt->format(DATE_ATOM));
        self::assertSame('520.000', $this->balance($raw->getId()));
        self::assertSame('480.000', $this->balance($prepared->getId()));
        self::assertSame(['500.000', '500.000'], $this->db()->fetchFirstColumn('SELECT expected_quantity FROM inventory_item WHERE inventory_id = ? ORDER BY ingredient_id', [$inventory->getId()]));
        self::assertSame(['520.000', '480.000'], $this->db()->fetchFirstColumn('SELECT counted_quantity FROM inventory_item WHERE inventory_id = ? ORDER BY ingredient_id', [$inventory->getId()]));
        self::assertSame(['20.000', '-20.000'], $this->db()->fetchFirstColumn("SELECT m.quantity FROM stock_movement m JOIN inventory_item ii ON ii.id = m.inventory_item_id WHERE ii.inventory_id = ? ORDER BY ii.ingredient_id", [$inventory->getId()]));
        self::assertSame([], $this->db()->fetchAllAssociative("SELECT m.id FROM stock_movement m JOIN inventory_item ii ON ii.id = m.inventory_item_id WHERE ii.inventory_id = ? AND (m.type <> 'INVENTORY_ADJUSTMENT' OR m.unit_cost_snapshot <> 0.01 OR m.created_by_id <> ? OR m.reason IS NULL)", [$inventory->getId(), $manager->getId()]));
        $this->assertLedger();
    }

    public function testZeroCountIsAcceptedWithoutReservationsAndDeductsAllPhysicalStockOnce(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$raw->getId()]);
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '0');
        $this->inventories()->validate($manager, $inventory->getId());
        self::assertSame('0.000', $this->balance($raw->getId()));
        self::assertSame('0.01000000', $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$raw->getId()]));
        self::assertSame('-1000.000', $this->db()->fetchOne("SELECT quantity FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT'"));
        try {
            $this->inventories()->validate($manager, $inventory->getId());
            self::fail('Inventory cannot be applied twice.');
        } catch (BusinessRuleViolation) {
            self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
            self::assertSame('0.000', $this->balance($raw->getId()));
        }
        $this->assertLedger();
    }

    public function testZeroDiscrepancyCreatesNoMovementAndInactiveStockCanBeCounted(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $this->recipes()->updateIngredient($manager, $raw->getId(), 'Inactive usable stock', '0', false);
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$raw->getId()]);
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '1000');
        self::assertSame([$raw->getId() => '0.000'], $this->inventories()->preview($manager, $inventory->getId()));
        $this->inventories()->validate($manager, $inventory->getId());
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        self::assertFalse($this->db()->fetchOne('SELECT is_active FROM ingredient WHERE id = ?', [$raw->getId()]));
    }

    #[DataProvider('invalidCounts')]
    public function testInvalidCountsCannotOverwriteAnUncountedLine(string $count): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$raw->getId()]);
        try {
            $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), $count);
            self::fail('Counts must be plain nonnegative decimals.');
        } catch (\InvalidArgumentException) {
            self::assertNull($this->db()->fetchOne('SELECT counted_quantity FROM inventory_item WHERE inventory_id = ?', [$inventory->getId()]));
            self::assertSame('1000.000', $this->balance($raw->getId()));
        }
    }

    public static function invalidCounts(): iterable
    {
        yield ['-1'];
        yield ['-0.0001'];
        yield ['1e3'];
        yield ['NaN'];
    }

    public function testOneReservationConflictRollsBackEveryInventoryAdjustment(): void
    {
        $manager = $this->staff();
        $first = $this->receivedRaw($manager, '1000', '10', 'First');
        $second = $this->receivedRaw($manager, '1000', '10', 'Second');
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$first->getId(), $second->getId()]);
        $this->reserve($manager, $second->getId(), '800');
        $this->inventories()->count($manager, $inventory->getId(), $first->getId(), '1100');
        $this->inventories()->count($manager, $inventory->getId(), $second->getId(), '700');
        try {
            $this->inventories()->validate($manager, $inventory->getId());
            self::fail('Physical counts below outstanding reservations require resolution first.');
        } catch (BusinessRuleViolation) {
            self::assertSame('1000.000', $this->balance($first->getId()));
            self::assertSame('1000.000', $this->balance($second->getId()));
            self::assertSame('800.000', $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$second->getId()]));
            self::assertSame(0, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT'"));
            self::assertSame(InventoryStatus::Draft->value, $this->db()->fetchOne('SELECT status FROM inventory WHERE id = ?', [$inventory->getId()]));
        }
    }

    public function testNetZeroInterveningMovementsStillRequireRecount(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$raw->getId()]);
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '1000');
        $this->clock->modify('+1 second');
        self::getContainer()->get(WasteService::class)->declare($manager, $raw->getId(), '100', Unit::Gram, 'Intervening waste.');
        $this->clock->modify('+1 second');
        $this->receive($manager, $raw->getId(), '100', '1');
        self::assertSame('1000.000', $this->balance($raw->getId()));
        try {
            $this->inventories()->validate($manager, $inventory->getId());
            self::fail('Equal physical quantity cannot hide intervening movement history.');
        } catch (BusinessRuleViolation) {
            self::assertSame(InventoryStatus::Draft->value, $this->db()->fetchOne('SELECT status FROM inventory WHERE id = ?', [$inventory->getId()]));
            self::assertSame(0, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT'"));
        }
        $this->clock->modify('+2 seconds');
        $refreshed = $this->inventories()->refresh($manager, $inventory->getId());
        self::assertSame('2026-12-02T08:00:06+00:00', $refreshed->createdAt->format(DATE_ATOM));
        self::assertNull($this->inventories()->preview($manager, $inventory->getId())[$raw->getId()]);
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '1000');
        self::assertSame(InventoryStatus::Validated, $this->inventories()->validate($manager, $inventory->getId())->status);
    }

    public function testRefreshReplacesExpectedSnapshotAndResetsAllCountsAfterMovement(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$raw->getId()]);
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '990');
        $this->clock->modify('+1 second');
        self::getContainer()->get(WasteService::class)->declare($manager, $raw->getId(), '100', Unit::Gram, 'Moved while counting.');
        $this->clock->modify('+2 seconds');
        $this->inventories()->refresh($manager, $inventory->getId());
        self::assertSame(['expected_quantity' => '900.000', 'counted_quantity' => null], $this->db()->fetchAssociative('SELECT expected_quantity, counted_quantity FROM inventory_item WHERE inventory_id = ?', [$inventory->getId()]));
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '900');
        $this->inventories()->validate($manager, $inventory->getId());
        self::assertSame('900.000', $this->balance($raw->getId()));
        self::assertSame(0, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT'"));
    }

    public function testSameSecondOpeningMovementConservativelyRequiresRefreshAndRecount(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        // Both instants intentionally share the schema's whole-second precision.
        $inventory = $this->inventories()->create($manager, [$raw->getId()]);
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '1000');
        try {
            $this->inventories()->validate($manager, $inventory->getId());
            self::fail('An equal timestamp cannot prove that stock was unchanged after snapshot.');
        } catch (BusinessRuleViolation) {
            self::assertSame(InventoryStatus::Draft->value, $this->db()->fetchOne('SELECT status FROM inventory WHERE id = ?', [$inventory->getId()]));
        }
        $this->clock->modify('+2 seconds');
        $this->inventories()->refresh($manager, $inventory->getId());
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '1000');
        self::assertSame(InventoryStatus::Validated, $this->inventories()->validate($manager, $inventory->getId())->status);
    }

    public function testUnexpectedPhysicalDivergenceIsNotOverwrittenWithoutRecount(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$raw->getId()]);
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '1000');
        $this->db()->executeStatement('UPDATE ingredient SET stock_quantity = 1001 WHERE id = ?', [$raw->getId()]);
        $this->expectException(BusinessRuleViolation::class);
        $this->inventories()->validate($manager, $inventory->getId());
    }

    public function testPositiveAdjustmentRequiresAnEstablishedStockValuation(): void
    {
        $manager = $this->staff();
        $raw = $this->recipes()->createIngredient($manager, 'Unknown valuation', IngredientType::Raw, Unit::Gram);
        $inventory = $this->inventories()->create($manager, [$raw->getId()]);
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '1');
        try {
            $this->inventories()->validate($manager, $inventory->getId());
            self::fail('A positive count must not fabricate a purchase valuation.');
        } catch (BusinessRuleViolation) {
            self::assertSame('0.000', $this->balance($raw->getId()));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        }
    }

    #[DataProvider('validatedServiceMutations')]
    public function testValidatedInventoriesRejectFurtherServiceChanges(string $operation): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$raw->getId()]);
        $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '1000');
        $this->inventories()->validate($manager, $inventory->getId());
        $this->expectException(BusinessRuleViolation::class);
        $operation === 'count'
            ? $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '999')
            : $this->inventories()->refresh($manager, $inventory->getId());
    }

    public static function validatedServiceMutations(): iterable
    {
        yield ['count'];
        yield ['refresh'];
    }

    #[DataProvider('validatedOrmMutations')]
    public function testValidatedInventoryHistoryIsImmutableIncludingLazyParentLines(string $operation): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $other = $this->recipes()->createIngredient($manager, 'Other', IngredientType::Raw, Unit::Gram);
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$raw->getId()]);
        $line = $this->inventories()->count($manager, $inventory->getId(), $raw->getId(), '900');
        $this->inventories()->validate($manager, $inventory->getId());
        $this->em()->clear();
        if ($operation === 'status') {
            $managed = $this->em()->find(Inventory::class, $inventory->getId());
            $managed->status = InventoryStatus::Draft;
        } elseif ($operation === 'insert') {
            $managed = $this->em()->find(Inventory::class, $inventory->getId());
            $this->em()->persist(new InventoryItem($managed, $this->em()->getReference(Ingredient::class, $other->getId()), '0', '0'));
        } else {
            $managedLine = $this->em()->find(InventoryItem::class, $line->getId());
            if ($operation === 'delete') {
                $this->em()->remove($managedLine);
            } elseif ($operation === 'expected') {
                $managedLine->expectedQuantity = '999';
            } else {
                $managedLine->countedQuantity = '999';
            }
        }
        $this->expectException(BusinessRuleViolation::class);
        $this->em()->flush();
    }

    public static function validatedOrmMutations(): iterable
    {
        yield ['status'];
        yield ['insert'];
        yield ['delete'];
        yield ['expected'];
        yield ['counted'];
    }

    #[DataProvider('employeeRoles')]
    public function testInventoryOperationsAreManagerOnly(UserRole $role): void
    {
        $actor = $this->staff($role);
        foreach (['create', 'count', 'preview', 'refresh', 'validate'] as $operation) {
            try {
                match ($operation) {
                    'create' => $this->inventories()->create($actor, []),
                    'count' => $this->inventories()->count($actor, 1, 1, '0'),
                    'preview' => $this->inventories()->preview($actor, 1),
                    'refresh' => $this->inventories()->refresh($actor, 1),
                    'validate' => $this->inventories()->validate($actor, 1),
                };
                self::fail('Physical inventory is restricted to managers.');
            } catch (AccessDeniedException) {
                self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM inventory'));
            }
        }
    }

    public static function employeeRoles(): iterable
    {
        yield [UserRole::Chef];
        yield [UserRole::Waiter];
    }

    public function testIngredientOutsideSessionCannotReceiveACount(): void
    {
        $manager = $this->staff();
        $raw = $this->receivedRaw($manager, '1000', '10');
        $other = $this->recipes()->createIngredient($manager, 'Other', IngredientType::Raw, Unit::Gram);
        $this->clock->modify('+2 seconds');
        $inventory = $this->inventories()->create($manager, [$raw->getId()]);
        $this->expectException(BusinessRuleViolation::class);
        $this->inventories()->count($manager, $inventory->getId(), $other->getId(), '0');
    }

    private function receivedRaw(User $manager, string $quantity, string $price, string $name = 'Raw'): Ingredient
    {
        $raw = $this->recipes()->createIngredient($manager, $name, IngredientType::Raw, Unit::Gram);
        $this->receive($manager, $raw->getId(), $quantity, $price);

        return $raw;
    }

    private function receive(User $manager, int $ingredientId, string $quantity, string $price): void
    {
        $catalog = self::getContainer()->get(PurchasingCatalogService::class);
        $supplier = $catalog->saveSupplier($manager, null, 'Supplier');
        $product = $catalog->saveProduct($manager, null, $ingredientId, 'Product', $quantity, Unit::Gram);
        $purchases = self::getContainer()->get(PurchaseService::class);
        $purchase = $purchases->create($manager, $supplier->getId(), [['productId' => $product->getId(), 'quantity' => '1', 'unitPrice' => $price]]);
        $purchases->order($manager, $purchase->getId());
        $purchases->receive($manager, $purchase->getId());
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

    private function inventories(): InventoryService
    {
        return self::getContainer()->get(InventoryService::class);
    }

    private function balance(int $id): string
    {
        return $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$id]);
    }

    private function assertLedger(): void
    {
        self::assertSame([], $this->db()->fetchAllAssociative('SELECT i.id FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0) OR i.reserved_quantity < 0 OR i.stock_quantity < i.reserved_quantity'));
    }
}
