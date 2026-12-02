<?php

declare(strict_types=1);

namespace App\Tests\Stock\Integration;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Menu\Entity\Dish;
use App\Menu\Entity\DishIngredient;
use App\Menu\Entity\Ingredient;
use App\Menu\Entity\IngredientComponent;
use App\Menu\Enum\IngredientType;
use App\Menu\Enum\PricingMode;
use App\Order\Entity\CustomerOrder;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\OrderItem;
use App\Order\Entity\RestaurantTable;
use App\Order\Enum\OrderItemStatus;
use App\Order\Enum\OrderStatus;
use App\Purchasing\Entity\Purchase;
use App\Purchasing\Entity\PurchasedProduct;
use App\Purchasing\Entity\PurchaseItem;
use App\Purchasing\Entity\Supplier;
use App\Purchasing\Enum\PurchaseStatus;
use App\Shared\Enum\Capability;
use App\Shared\Enum\Unit;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use App\Stock\Entity\Inventory;
use App\Stock\Entity\InventoryItem;
use App\Stock\Entity\ProductionBatch;
use App\Stock\Entity\StockMovement;
use App\Stock\Enum\InventoryStatus;
use App\Stock\Enum\StockMovementType;
use App\Stock\Service\StockService;
use App\Tests\Shared\Support\BusinessTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class StockLedgerTest extends BusinessTestCase
{
    private int $reference = 0;

    public function testReceiptWeightedCostAndWasteKeepPhysicalLedgerAndAuditSnapshots(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $first = $this->receive($actor, $ingredient->getId(), '100', '10');
        $second = $this->receive($actor, $ingredient->getId(), '200', '40');
        self::assertSame('300.000', $this->balance($ingredient->getId()));
        self::assertSame('0.16666667', $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        $waste = $this->waste($actor, $ingredient->getId(), '20');
        self::assertSame('280.000', $this->balance($ingredient->getId()));
        self::assertSame('0.16666667', $waste->unitCostSnapshot);
        self::assertSame('-20.000', $waste->quantity);
        self::assertSame($actor->getId(), $waste->createdBy->getId());
        self::assertNotNull($first->purchaseItem);
        self::assertNotNull($second->purchaseItem);
        self::assertSame('0.10000000', $this->db()->fetchOne('SELECT unit_cost_snapshot FROM stock_movement WHERE id = ?', [$first->getId()]));
        $this->assertLedger();
    }

    public function testInsufficientUnreservedStockRollsBackAllPriorChangesInTheUseCase(): void
    {
        $actor = $this->staff();
        $first = $this->ingredient('First');
        $second = $this->ingredient('Second');
        $this->receive($actor, $first->getId(), '10', '2');
        $this->receive($actor, $second->getId(), '1', '1');
        try {
            $this->execute($actor, Capability::Waste, function () use ($first, $second): void {
                $locked = $this->locks()->ingredients([$first->getId(), $second->getId()]);
                $this->stock()->decrease($locked[$first->getId()], '5', StockMovementType::Waste, null, 'First waste.');
                $this->stock()->decrease($locked[$second->getId()], '2', StockMovementType::Waste, null, 'Insufficient second ingredient.');
            });
            self::fail('A shortage must roll back the entire operation.');
        } catch (BusinessRuleViolation) {
            self::assertSame('10.000', $this->balance($first->getId()));
            self::assertSame('1.000', $this->balance($second->getId()));
            self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
            $this->assertLedger();
        }
    }

    public function testReserveReleaseAndReplayPreserveOwnershipWithoutPhysicalMovements(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $this->receive($actor, $ingredient->getId(), '10', '2');
        $requirements = $this->requirements($actor, [$ingredient->getId() => '7']);
        $this->reserve($actor, $requirements);
        self::assertSame('7.000', $this->reserved($ingredient->getId()));
        self::assertSame('10.000', $this->balance($ingredient->getId()));
        try {
            $this->reserve($actor, $requirements);
            self::fail('The same requirements cannot reserve twice.');
        } catch (BusinessRuleViolation) {
            self::assertSame('7.000', $this->reserved($ingredient->getId()));
        }
        $this->release($actor, $requirements);
        self::assertSame('0.000', $this->reserved($ingredient->getId()));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        try {
            $this->release($actor, $requirements);
            self::fail('A terminal item cannot release another item reservation.');
        } catch (BusinessRuleViolation) {
            self::assertSame('0.000', $this->reserved($ingredient->getId()));
        }
        $this->assertLedger();
    }

    public function testReservationShortageRollsBackEveryIngredientAndDoesNotOversell(): void
    {
        $actor = $this->staff();
        $first = $this->ingredient('First');
        $second = $this->ingredient('Second');
        $this->receive($actor, $first->getId(), '10', '2');
        $this->receive($actor, $second->getId(), '1', '1');
        $requirements = $this->requirements($actor, [$first->getId() => '5', $second->getId() => '2']);
        try {
            $this->reserve($actor, $requirements);
            self::fail('Combined reservation is atomic.');
        } catch (BusinessRuleViolation) {
            self::assertSame('0.000', $this->reserved($first->getId()));
            self::assertSame('0.000', $this->reserved($second->getId()));
            self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        }
    }

    public function testWasteCannotUseStockReservedByAnOrder(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $this->receive($actor, $ingredient->getId(), '10', '2');
        $this->reserve($actor, $this->requirements($actor, [$ingredient->getId() => '8']));
        try {
            $this->waste($actor, $ingredient->getId(), '3');
            self::fail('Reserved stock cannot be silently wasted.');
        } catch (BusinessRuleViolation) {
            self::assertSame('10.000', $this->balance($ingredient->getId()));
            self::assertSame('8.000', $this->reserved($ingredient->getId()));
        }
    }

    public function testServingUsesOwnedSnapshotQuantitiesAndCurrentCostExactlyOnce(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $this->receive($actor, $ingredient->getId(), '6', '2');
        $requirements = $this->requirements($actor, [$ingredient->getId() => '3']);
        $this->reserve($actor, $requirements);
        $this->receive($actor, $ingredient->getId(), '6', '6');
        $total = $this->consume($actor, $requirements);
        self::assertSame('2.00000001', $total);
        self::assertSame('9.000', $this->balance($ingredient->getId()));
        self::assertSame('0.000', $this->reserved($ingredient->getId()));
        self::assertSame('0.66666667', $this->db()->fetchOne('SELECT unit_cost_snapshot FROM order_ingredient WHERE id = ?', [$requirements[0]]));
        self::assertSame(['quantity' => '-3.000', 'unit_cost_snapshot' => '0.66666667', 'type' => 'SERVING'], $this->db()->fetchAssociative('SELECT quantity, unit_cost_snapshot, type FROM stock_movement WHERE order_ingredient_id = ?', [$requirements[0]]));
        try {
            $this->consume($actor, $requirements);
            self::fail('A served item cannot consume stock twice.');
        } catch (BusinessRuleViolation) {
            self::assertSame('9.000', $this->balance($ingredient->getId()));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement WHERE order_ingredient_id = ?', [$requirements[0]]));
        }
        $this->assertLedger();
    }

    public function testConsumptionTotalPreservesMoreThanEightCostDecimalPlaces(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $this->receive($actor, $ingredient->getId(), '1000000', '0.01');
        $requirements = $this->requirements($actor, [$ingredient->getId() => '0.1']);
        $this->reserve($actor, $requirements);
        self::assertSame('0.000000001', $this->consume($actor, $requirements));
        self::assertSame('0.00000001', $this->db()->fetchOne('SELECT unit_cost_snapshot FROM stock_movement WHERE order_ingredient_id = ?', [$requirements[0]]));
    }

    public function testPreparedCancellationConsumesReservationAsWasteAndCannotReplay(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $this->receive($actor, $ingredient->getId(), '10', '2');
        $requirements = $this->requirements($actor, [$ingredient->getId() => '4']);
        $this->reserve($actor, $requirements);
        self::assertSame('0.8', $this->consume($actor, $requirements, true));
        self::assertSame('6.000', $this->balance($ingredient->getId()));
        self::assertSame('0.000', $this->reserved($ingredient->getId()));
        self::assertSame('WASTE', $this->db()->fetchOne('SELECT type FROM stock_movement WHERE order_ingredient_id = ?', [$requirements[0]]));
        $this->expectException(BusinessRuleViolation::class);
        $this->consume($actor, $requirements, true);
    }

    public function testAvailabilityTracksReservationReleaseShortageAndRestockWithoutReactivation(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $this->receive($actor, $ingredient->getId(), '10', '2');
        $dish = $this->stockedDish($ingredient, '6', false);
        self::assertTrue($this->available($dish->getId()));
        $requirements = $this->requirements($actor, [$ingredient->getId() => '5']);
        $this->reserve($actor, $requirements);
        self::assertFalse($this->available($dish->getId()));
        $this->release($actor, $requirements);
        self::assertTrue($this->available($dish->getId()));
        $this->waste($actor, $ingredient->getId(), '5');
        self::assertFalse($this->available($dish->getId()));
        $this->receive($actor, $ingredient->getId(), '1', '0.2');
        self::assertTrue($this->available($dish->getId()));
        self::assertFalse($this->db()->fetchOne('SELECT is_active FROM dish WHERE id = ?', [$dish->getId()]));
    }

    public function testPreparedStockIsConsumedDirectlyWhenItsRawComponentIsExhausted(): void
    {
        $actor = $this->staff();
        $raw = $this->ingredient('Raw');
        $this->receive($actor, $raw->getId(), '10', '2');
        $prepared = new Ingredient('Sauce', IngredientType::Prepared, Unit::Millilitre, recipe: 'Cook.', yieldQuantity: '10');
        $component = new IngredientComponent($prepared, $this->em()->getReference(Ingredient::class, $raw->getId()), '10');
        $this->save($prepared, $component);
        $this->execute($actor, Capability::Production, function (User $fresh) use ($raw, $prepared): void {
            $locked = $this->locks()->ingredients([$raw->getId(), $prepared->getId()]);
            $batch = new ProductionBatch($locked[$prepared->getId()], $fresh, '10', '10', '2');
            $this->save($batch);
            $this->stock()->decrease($locked[$raw->getId()], '10', StockMovementType::ProductionInput, $batch, 'Direct production input.');
            $this->stock()->increase($locked[$prepared->getId()], '10', '2', StockMovementType::ProductionOutput, $batch, 'Actual output.');
        });
        $dish = $this->stockedDish($prepared, '1');
        self::assertSame('0.000', $this->balance($raw->getId()));
        self::assertTrue($this->available($dish->getId()));
        $requirements = $this->requirements($actor, [$prepared->getId() => '1']);
        $this->reserve($actor, $requirements);
        self::assertSame('0.2', $this->consume($actor, $requirements));
        self::assertSame('9.000', $this->balance($prepared->getId()));
        self::assertSame('0.000', $this->balance($raw->getId()));
        self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE ingredient_id = ? AND quantity < 0", [$raw->getId()]));
        $this->assertLedger();
    }

    public function testPositiveInventoryAdjustmentRequiresKnownValuationAndPreservesIt(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $unknown = $this->ingredient('Unknown');
        $this->receive($actor, $ingredient->getId(), '10', '2');
        $this->execute($actor, Capability::Inventory, function (User $fresh) use ($ingredient, $unknown): void {
            $locked = $this->locks()->ingredients([$ingredient->getId(), $unknown->getId()]);
            self::assertTrue($this->stock()->knownValuation($locked[$ingredient->getId()]));
            self::assertFalse($this->stock()->knownValuation($locked[$unknown->getId()]));
            $inventory = new Inventory($fresh, 'I-1', InventoryStatus::Draft);
            $line = new InventoryItem($inventory, $locked[$ingredient->getId()], '10', '12');
            $this->save($inventory, $line);
            $this->stock()->increase($locked[$ingredient->getId()], '2', '0.4', StockMovementType::InventoryAdjustment, $line, 'Counted surplus at current cost.');
            $inventory->status = InventoryStatus::Validated;
        });
        self::assertSame('12.000', $this->balance($ingredient->getId()));
        self::assertSame('0.20000000', $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertNotFalse($this->db()->fetchOne("SELECT inventory_item_id FROM stock_movement WHERE type = 'INVENTORY_ADJUSTMENT'"));
        $this->assertLedger();
    }

    public function testKnownFreeReceiptIsDistinguishedFromMissingValuation(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $this->receive($actor, $ingredient->getId(), '10', '0');
        $this->execute($actor, Capability::Inventory, function () use ($ingredient): void {
            self::assertTrue($this->stock()->knownValuation($this->locks()->get(Ingredient::class, $ingredient->getId())));
        });
        self::assertSame('0.00000000', $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$ingredient->getId()]));
    }

    public function testReceiptProvenanceCannotBeAppliedTwice(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $movement = $this->receive($actor, $ingredient->getId(), '10', '2');
        try {
            $this->execute($actor, Capability::Purchasing, function () use ($ingredient, $movement): void {
                $source = $this->locks()->get(PurchaseItem::class, $movement->purchaseItem->getId());
                $this->stock()->increase($this->locks()->get(Ingredient::class, $ingredient->getId()), '10', '2', StockMovementType::Purchase, $source, 'Replay.');
            });
            self::fail('The same purchase line cannot post twice.');
        } catch (BusinessRuleViolation) {
            self::assertSame('10.000', $this->balance($ingredient->getId()));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        }
    }

    #[DataProvider('receiptSourceMismatches')]
    public function testReceiptCannotContradictQuantityValueOrIngredientSnapshots(string $mismatch): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $other = $this->ingredient('Other');
        $movement = $this->receive($actor, $ingredient->getId(), '10', '2');
        try {
            $this->execute($actor, Capability::Purchasing, function () use ($ingredient, $other, $movement, $mismatch): void {
                $source = $this->locks()->get(PurchaseItem::class, $movement->purchaseItem->getId());
                $target = $this->locks()->get(Ingredient::class, $mismatch === 'ingredient' ? $other->getId() : $ingredient->getId());
                $this->stock()->increase($target, $mismatch === 'quantity' ? '11' : '10', $mismatch === 'value' ? '3' : '2', StockMovementType::Purchase, $source, 'Contradictory source.');
            });
            self::fail('Movement provenance must match its financial and physical snapshots.');
        } catch (BusinessRuleViolation $error) {
            self::assertStringContainsString('match', $error->getMessage());
            self::assertSame('10.000', $this->balance($ingredient->getId()));
            self::assertSame('0.000', $this->balance($other->getId()));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        }
    }

    public static function receiptSourceMismatches(): iterable
    {
        yield ['quantity'];
        yield ['value'];
        yield ['ingredient'];
    }

    public function testIncompleteAndDuplicateRequirementListsCannotManipulateReservations(): void
    {
        $actor = $this->staff();
        $first = $this->ingredient('First');
        $second = $this->ingredient('Second');
        $this->receive($actor, $first->getId(), '10', '2');
        $this->receive($actor, $second->getId(), '10', '2');
        $requirements = $this->requirements($actor, [$first->getId() => '2', $second->getId() => '3']);
        $this->reserve($actor, $requirements);
        foreach (['release', 'consume', 'duplicate'] as $operation) {
            try {
                if ($operation === 'release') {
                    $this->release($actor, [$requirements[0]]);
                } elseif ($operation === 'consume') {
                    $this->consume($actor, [$requirements[0]]);
                } else {
                    $this->reserve($actor, [$requirements[0], $requirements[0], $requirements[1]]);
                }
                self::fail('Only complete, distinct item requirements may alter ownership.');
            } catch (BusinessRuleViolation) {
                self::assertSame('2.000', $this->reserved($first->getId()));
                self::assertSame('3.000', $this->reserved($second->getId()));
                self::assertSame('10.000', $this->balance($first->getId()));
                self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
            }
        }
    }

    public function testSharedIngredientDemandIsAggregatedAcrossDifferentOrderItems(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $this->receive($actor, $ingredient->getId(), '10', '2');
        $first = $this->requirements($actor, [$ingredient->getId() => '6']);
        $second = $this->requirements($actor, [$ingredient->getId() => '5']);
        try {
            $this->reserve($actor, [...$first, ...$second]);
            self::fail('Each item individually fits, but the combined demand does not.');
        } catch (BusinessRuleViolation) {
            self::assertSame('0.000', $this->reserved($ingredient->getId()));
            self::assertSame('10.000', $this->balance($ingredient->getId()));
        }
    }

    public function testUnknownValuationCannotBeInventedByPositiveInventoryAdjustment(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        try {
            $this->execute($actor, Capability::Inventory, function (User $fresh) use ($ingredient): void {
                $locked = $this->locks()->get(Ingredient::class, $ingredient->getId());
                $inventory = new Inventory($fresh, 'UNKNOWN-VALUATION', InventoryStatus::Draft);
                $line = new InventoryItem($inventory, $locked, '0', '2');
                $this->save($inventory, $line);
                $this->stock()->increase($locked, '2', '0', StockMovementType::InventoryAdjustment, $line, 'Unknown surplus valuation.');
            });
            self::fail('Missing valuation must be resolved explicitly.');
        } catch (BusinessRuleViolation $error) {
            self::assertStringContainsString('valuation', $error->getMessage());
            self::assertSame('0.000', $this->balance($ingredient->getId()));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        }
    }

    public function testBalanceOverflowRollsBackReceiptAndMovement(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $this->receive($actor, $ingredient->getId(), '99999999999999999.999', '0');
        try {
            $this->receive($actor, $ingredient->getId(), '0.001', '0');
            self::fail('Overflow cannot reach PostgreSQL as a partial receipt.');
        } catch (\OverflowException) {
            self::assertSame('99999999999999999.999', $this->balance($ingredient->getId()));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM purchase'));
        }
    }

    #[DataProvider('appendOnlyChanges')]
    public function testPersistedLedgerEntriesCannotBeEditedOrDeleted(string $change): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $movement = $this->receive($actor, $ingredient->getId(), '10', '2');
        $this->expectException(BusinessRuleViolation::class);
        if ($change === 'delete') {
            $this->em()->remove($movement);
        } else {
            $movement->quantity = '20.000';
        }
        $this->em()->flush();
    }

    public static function appendOnlyChanges(): iterable
    {
        yield ['edit'];
        yield ['delete'];
    }

    public function testStockCannotBeMutatedOutsideAnAuthorizedUseCase(): void
    {
        $ingredient = $this->ingredient();
        $this->expectException(\LogicException::class);
        $this->stock()->decrease($ingredient, '1', StockMovementType::Waste, null, 'No actor or transaction.');
    }

    public function testWaiterCannotEnterKitchenStockMutation(): void
    {
        $waiter = $this->staff(UserRole::Waiter);
        $ingredient = $this->ingredient();
        $this->expectException(AccessDeniedException::class);
        $this->waste($waiter, $ingredient->getId(), '1');
    }

    private function receive(User $actor, int $id, string $quantity, string $value): StockMovement
    {
        $reference = 'P-' . ++$this->reference;

        return $this->execute($actor, Capability::Purchasing, function () use ($id, $quantity, $value, $reference): StockMovement {
            $ingredient = $this->locks()->get(Ingredient::class, $id);
            $supplier = new Supplier('Supplier');
            $product = new PurchasedProduct($ingredient, 'Package', $quantity);
            $purchase = new Purchase($reference, $supplier, PurchaseStatus::Ordered);
            $item = new PurchaseItem($purchase, $product, '1', $quantity, Decimal::money($value));
            $this->save($supplier, $product, $purchase, $item);
            $movement = $this->stock()->increase($ingredient, $quantity, $value, StockMovementType::Purchase, $item, 'Confirmed receipt.');
            $purchase->status = PurchaseStatus::Received;
            $purchase->receivedAt = $movement->createdAt;

            return $movement;
        });
    }

    private function waste(User $actor, int $id, string $quantity): StockMovement
    {
        return $this->execute($actor, Capability::Waste, fn (): StockMovement => $this->stock()->decrease($this->locks()->get(Ingredient::class, $id), $quantity, StockMovementType::Waste, null, 'Spoilage.'));
    }

    /** @return list<int> */
    private function requirements(User $actor, array $quantities): array
    {
        $reference = ++$this->reference;
        $table = new RestaurantTable($reference, 4);
        $dish = new Dish('Order snapshot dish', 'STARTER', '10', '0', PricingMode::Manual, recipe: 'Cook.');
        $order = new CustomerOrder('O-' . $reference, $table, $this->em()->getReference(User::class, $actor->getId()), OrderStatus::Confirmed);
        $item = new OrderItem($order, $dish, 'Order snapshot dish', 1, '10', '0', OrderItemStatus::Pending);
        $entities = [$table, $dish, $order, $item];
        $requirements = [];
        foreach ($quantities as $id => $quantity) {
            $requirement = new OrderIngredient($item, $this->em()->getReference(Ingredient::class, $id), $quantity, '0');
            $entities[] = $requirement;
            $requirements[] = $requirement;
        }
        $this->save(...$entities);

        return array_map(static fn (OrderIngredient $line): int => $line->getId(), $requirements);
    }

    private function reserve(User $actor, array $ids): void
    {
        $this->execute($actor, Capability::Orders, function () use ($ids): void {
            $this->stock()->reserve($this->lockedRequirements($ids));
        });
    }

    private function release(User $actor, array $ids): void
    {
        $this->execute($actor, Capability::Orders, function () use ($ids): void {
            $lines = $this->lockedRequirements($ids);
            $this->stock()->release($lines);
            foreach ($lines as $line) {
                $line->orderItem->status = OrderItemStatus::Cancelled;
            }
        });
    }

    private function consume(User $actor, array $ids, bool $waste = false): string
    {
        return $this->execute($actor, $waste ? Capability::Kitchen : Capability::Serve, function () use ($ids, $waste): string {
            $lines = $this->lockedRequirements($ids);
            $total = $this->stock()->consume($lines, $waste, $waste ? 'Inputs already used during preparation.' : null);
            foreach ($lines as $line) {
                $line->orderItem->status = $waste ? OrderItemStatus::Cancelled : OrderItemStatus::Served;
            }

            return $total;
        });
    }

    /** @return list<OrderIngredient> */
    private function lockedRequirements(array $ids): array
    {
        return array_map(fn (int $id): OrderIngredient => $this->locks()->get(OrderIngredient::class, $id), $ids);
    }

    private function ingredient(string $name = 'Raw'): Ingredient
    {
        $ingredient = new Ingredient($name, IngredientType::Raw, Unit::Gram);
        $this->save($ingredient);

        return $ingredient;
    }

    private function stockedDish(Ingredient $ingredient, string $quantity, bool $active = true): Dish
    {
        $dish = new Dish('Stocked dish', 'STARTER', '10', '0', PricingMode::Manual, recipe: 'Cook.', isActive: $active);
        $line = new DishIngredient($dish, $this->em()->getReference(Ingredient::class, $ingredient->getId()), $quantity);
        $this->save($dish, $line);

        return $dish;
    }

    private function execute(User $actor, Capability $capability, callable $operation): mixed
    {
        return self::getContainer()->get(BusinessTransaction::class)->run($actor, $capability, $operation);
    }

    private function stock(): StockService
    {
        return self::getContainer()->get(StockService::class);
    }

    private function locks(): EntityLock
    {
        return self::getContainer()->get(EntityLock::class);
    }

    private function balance(int $id): string
    {
        return $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$id]);
    }

    private function reserved(int $id): string
    {
        return $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$id]);
    }

    private function available(int $id): bool
    {
        return $this->db()->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$id]);
    }

    private function assertLedger(): void
    {
        self::assertSame([], $this->db()->fetchAllAssociative('SELECT i.id FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0) OR i.reserved_quantity < 0 OR i.stock_quantity < i.reserved_quantity'));
    }
}
