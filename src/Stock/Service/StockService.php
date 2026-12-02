<?php

declare(strict_types=1);

namespace App\Stock\Service;

use App\Menu\Entity\Ingredient;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\OrderItem;
use App\Order\Enum\OrderItemStatus;
use App\Order\Enum\OrderStatus;
use App\Purchasing\Entity\PurchaseItem;
use App\Shared\Enum\Capability;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use App\Stock\Entity\InventoryItem;
use App\Stock\Entity\ProductionBatch;
use App\Stock\Entity\StockMovement;
use App\Stock\Enum\StockMovementType;
use App\Stock\Exception\InsufficientStock;
use App\Stock\Repository\StockRepository;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Internal ledger writer. Every method participates in an authorized use case. */
final readonly class StockService
{
    public function __construct(
        private EntityManagerInterface $em,
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private StockRepository $stock,
        private ClockInterface $clock,
    ) {
    }

    public function increase(Ingredient $ingredient, string $quantity, string $incomingValue, StockMovementType $type, PurchaseItem|ProductionBatch|InventoryItem $source, string $reason): StockMovement
    {
        $this->authorize($type);
        $ingredient = $this->locks->get(Ingredient::class, $this->id($ingredient));
        $quantity = Decimal::quantity($quantity);
        $incomingValue = Decimal::nonNegative($incomingValue);
        if ($source instanceof PurchaseItem
            && (Decimal::compare($quantity, Decimal::quantity(Decimal::mul($source->quantity, $source->packageQuantitySnapshot))) !== 0
                || Decimal::compare($incomingValue, Decimal::mul($source->quantity, $source->unitPrice)) !== 0)) {
            throw new BusinessRuleViolation('Receipt quantity and value must match the purchase snapshots.');
        }
        if ($source instanceof ProductionBatch
            && (Decimal::compare($quantity, $source->producedQuantity) !== 0 || Decimal::compare($incomingValue, $source->totalCost) !== 0)) {
            throw new BusinessRuleViolation('Production output must match actual yield and batch cost.');
        }
        if ($type === StockMovementType::InventoryAdjustment) {
            $this->requireValuation($ingredient);
            if (Decimal::compare($incomingValue, Decimal::mul($quantity, $ingredient->unitCost)) !== 0) {
                throw new BusinessRuleViolation('Positive inventory adjustments use the current unit cost.');
            }
            $unitCost = $ingredient->unitCost;
        } else {
            $unitCost = Decimal::cost(Decimal::div($incomingValue, $quantity));
            if (Decimal::compare($incomingValue, '0') > 0 && Decimal::compare($unitCost, '0') === 0) {
                throw new BusinessRuleViolation('The incoming per-unit valuation cannot be represented at eight decimals.');
            }
        }
        $movement = $this->movement($ingredient, $type, $quantity, $unitCost, $source, $reason);
        $ingredient->unitCost = StockMath::weightedAverage($ingredient->stockQuantity, $ingredient->unitCost, $quantity, $incomingValue);
        $ingredient->stockQuantity = Decimal::quantity(Decimal::add($ingredient->stockQuantity, $quantity));
        $this->em->persist($movement);
        $this->em->flush();

        return $movement;
    }

    public function decrease(Ingredient $ingredient, string $quantity, StockMovementType $type, ProductionBatch|InventoryItem|null $source, string $reason): StockMovement
    {
        $this->authorize($type);
        $ingredient = $this->locks->get(Ingredient::class, $this->id($ingredient));
        $quantity = Decimal::quantity($quantity);
        $this->assertAvailable([$this->id($ingredient) => $quantity], [$this->id($ingredient) => $ingredient]);
        $this->requireValuation($ingredient);
        $movement = $this->movement($ingredient, $type, Decimal::sub('0', $quantity), $ingredient->unitCost, $source, $reason);
        $ingredient->stockQuantity = Decimal::quantity(Decimal::sub($ingredient->stockQuantity, $quantity), false);
        $this->em->persist($movement);
        $this->em->flush();

        return $movement;
    }

    /** @param list<OrderIngredient> $requirements Persisted, complete ingredient sets per item. */
    public function reserve(array $requirements): void
    {
        $this->transactions->assertActive(Capability::Orders);
        $this->em->flush();
        [$requirements, $ingredients, $demand] = $this->requirements($requirements);
        foreach ($requirements as $requirement) {
            if ($requirement->orderItem->status !== OrderItemStatus::Pending) {
                throw new BusinessRuleViolation('Only newly confirmed pending items can be reserved.');
            }
        }
        $this->assertAvailable($demand, $ingredients);
        foreach ($demand as $id => $quantity) {
            $expected = Decimal::add($ingredients[$id]->reservedQuantity, $quantity);
            if (Decimal::compare($expected, $this->stock->outstanding($id)) !== 0) {
                throw new BusinessRuleViolation('The reservation is already applied or does not match persisted ownership.');
            }
        }
        foreach ($demand as $id => $quantity) {
            $ingredients[$id]->reservedQuantity = Decimal::quantity(Decimal::add($ingredients[$id]->reservedQuantity, $quantity), false);
        }
        $this->em->flush();
    }

    /** Terminal status must be flushed by the orchestrator before another sibling operation. */
    public function release(array $requirements): void
    {
        $this->transactions->assertActive(Capability::Orders, Capability::Kitchen);
        [$requirements, $ingredients, $demand] = $this->requirements($requirements);
        $this->assertOwnership($ingredients, $demand);
        foreach ($demand as $id => $quantity) {
            $ingredients[$id]->reservedQuantity = Decimal::quantity(Decimal::sub($ingredients[$id]->reservedQuantity, $quantity), false);
        }
        $this->em->flush();
    }

    /** @return string Exact cost from quantity(3) × actual unit cost(8), before currency rounding. */
    public function consume(array $requirements, bool $waste = false, ?string $reason = null): string
    {
        $this->transactions->assertActive($waste ? Capability::Kitchen : Capability::Serve);
        [$requirements, $ingredients, $demand] = $this->requirements($requirements);
        $this->assertOwnership($ingredients, $demand);
        if ($waste && ($reason === null || trim($reason) === '')) {
            throw new BusinessRuleViolation('A reason is required for used-input cancellation waste.');
        }
        $total = '0';
        foreach ($requirements as $requirement) {
            $ingredient = $ingredients[$this->id($requirement->ingredient)];
            $this->requireValuation($ingredient);
            $requirement->unitCostSnapshot = $ingredient->unitCost;
            $quantity = Decimal::quantity($requirement->quantity);
            $total = Decimal::add($total, Decimal::mul($quantity, $ingredient->unitCost));
            $ingredient->reservedQuantity = Decimal::quantity(Decimal::sub($ingredient->reservedQuantity, $quantity), false);
            $ingredient->stockQuantity = Decimal::quantity(Decimal::sub($ingredient->stockQuantity, $quantity), false);
            $movement = $this->movement($ingredient, $waste ? StockMovementType::Waste : StockMovementType::Serving,
                Decimal::sub('0', $quantity), $ingredient->unitCost, $requirement, $reason ?? 'Served order item');
            $this->em->persist($movement);
        }
        $this->em->flush();

        return $total;
    }

    /** @param array<int, string> $demand @param array<int, Ingredient> $ingredients */
    public function assertAvailable(array $demand, array $ingredients): void
    {
        $this->transactions->assertActive();
        foreach ($demand as $id => $quantity) {
            $quantity = Decimal::quantity($quantity);
            if (!isset($ingredients[$id]) || Decimal::compare(Decimal::sub($ingredients[$id]->stockQuantity, $ingredients[$id]->reservedQuantity), $quantity) < 0) {
                throw new InsufficientStock('Insufficient unreserved stock for ingredient '.$id.'.');
            }
        }
    }

    public function knownValuation(Ingredient $ingredient): bool
    {
        $this->transactions->assertActive();

        return Decimal::compare($ingredient->unitCost, '0') > 0 || $this->stock->hasValuation($this->id($ingredient));
    }

    /** Check global ownership while permitting other orders' valid reservations. */
    public function assertReservationLedger(array $ingredientIds): void
    {
        $this->transactions->assertActive();
        foreach ($this->locks->ingredients($ingredientIds) as $id => $ingredient) {
            if (Decimal::compare($ingredient->reservedQuantity, $this->stock->outstanding($id)) !== 0) {
                throw new BusinessRuleViolation('Reserved stock does not reconcile with outstanding item ownership.');
            }
        }
    }

    private function requireValuation(Ingredient $ingredient): void
    {
        if (!$this->knownValuation($ingredient)) {
            throw new BusinessRuleViolation('Unknown stock valuation requires manager resolution.');
        }
    }

    private function authorize(StockMovementType $type): void
    {
        $this->transactions->assertActive(match ($type) {
            StockMovementType::Purchase => Capability::Purchasing,
            StockMovementType::ProductionInput, StockMovementType::ProductionOutput => Capability::Production,
            StockMovementType::Waste => Capability::Waste,
            StockMovementType::InventoryAdjustment => Capability::Inventory,
            StockMovementType::Serving => throw new BusinessRuleViolation('Serving must consume owned reservations.'),
        });
    }

    private function movement(Ingredient $ingredient, StockMovementType $type, string $quantity, string $unitCost, PurchaseItem|ProductionBatch|OrderIngredient|InventoryItem|null $source, string $reason): StockMovement
    {
        $purchase = $source instanceof PurchaseItem ? $source : null;
        $batch = $source instanceof ProductionBatch ? $source : null;
        $requirement = $source instanceof OrderIngredient ? $source : null;
        $inventory = $source instanceof InventoryItem ? $source : null;
        MovementPolicy::validate($type, $quantity, $purchase, $batch, $requirement, $inventory, $reason);
        if ($inventory !== null && ($inventory->countedQuantity === null
            || Decimal::compare(Decimal::sub($inventory->countedQuantity, $inventory->expectedQuantity), $quantity) !== 0
            || Decimal::compare($inventory->expectedQuantity, $ingredient->stockQuantity) !== 0)) {
            throw new BusinessRuleViolation('An inventory adjustment must match its current physical count discrepancy.');
        }
        $sourceIngredient = $purchase?->product->ingredient ?? $requirement?->ingredient ?? $inventory?->ingredient;
        if ($sourceIngredient !== null && $this->id($sourceIngredient) !== $this->id($ingredient)) {
            throw new BusinessRuleViolation('A stock movement must match its source ingredient.');
        }
        if ($batch !== null && (($type === StockMovementType::ProductionOutput) !== ($this->id($batch->ingredient) === $this->id($ingredient)))) {
            throw new BusinessRuleViolation('Production source and movement direction do not match.');
        }
        if ($batch !== null && $type === StockMovementType::ProductionInput && $this->stock->batchCompleted($this->id($batch))) {
            throw new BusinessRuleViolation('A completed production batch cannot receive additional inputs.');
        }
        if ($source !== null) {
            $column = match (true) {
                $purchase !== null => 'purchase_item_id',
                $batch !== null => 'production_batch_id',
                $inventory !== null => 'inventory_item_id',
                default => null,
            };
            if ($column !== null && $this->stock->sourceWasApplied($column, $this->id($source), $type->value, $this->id($ingredient))) {
                throw new BusinessRuleViolation('This physical stock source was already applied.');
            }
        }

        return new StockMovement($ingredient, $this->transactions->assertActive(), $type,
            Decimal::storage($quantity, 20, 3), Decimal::cost($unitCost), $batch, $purchase, $requirement, $inventory,
            trim($reason), $this->clock->now()->setTimezone(new DateTimeZone('UTC')));
    }

    /** @return array{list<OrderIngredient>, array<int, Ingredient>, array<int, string>} */
    private function requirements(array $sources): array
    {
        if ($sources === []) {
            throw new BusinessRuleViolation('An item must have persisted ingredient requirements.');
        }
        $requirements = [];
        $perItem = [];
        $demand = [];
        foreach ($sources as $source) {
            if (!$source instanceof OrderIngredient || isset($requirements[$this->id($source)])) {
                throw new BusinessRuleViolation('Distinct persisted ingredient requirements are required.');
            }
            $source = $this->locks->get(OrderIngredient::class, $this->id($source));
            $item = $this->locks->get(OrderItem::class, $this->id($source->orderItem));
            if (!in_array($item->status, [OrderItemStatus::Pending, OrderItemStatus::Preparing, OrderItemStatus::Ready], true)
                || !in_array($item->order->status, [OrderStatus::Draft, OrderStatus::Confirmed], true)
                || $this->stock->hasRequirementMovement($this->id($source))) {
                throw new BusinessRuleViolation('This item reservation is terminal or already consumed.');
            }
            $requirements[$this->id($source)] = $source;
            $perItem[$this->id($item)][] = $this->id($source);
            $id = $this->id($source->ingredient);
            $demand[$id] = Decimal::add($demand[$id] ?? '0', Decimal::quantity($source->quantity));
        }
        foreach ($perItem as $id => $ids) {
            sort($ids, SORT_NUMERIC);
            if ($ids !== $this->stock->requirementIds($id)) {
                throw new BusinessRuleViolation('All requirements of each affected item must be handled together.');
            }
        }

        return [array_values($requirements), $this->locks->ingredients(array_keys($demand)), $demand];
    }

    private function assertOwnership(array $ingredients, array $demand): void
    {
        foreach ($demand as $id => $quantity) {
            if (Decimal::compare($ingredients[$id]->reservedQuantity, $this->stock->outstanding($id)) !== 0
                || Decimal::compare($ingredients[$id]->reservedQuantity, $quantity) < 0) {
                throw new BusinessRuleViolation('Reservation ownership does not reconcile with outstanding requirements.');
            }
        }
    }

    private function id(object $entity): int
    {
        return $entity->getId() ?? throw new BusinessRuleViolation('Persist the movement source before changing stock.');
    }
}
