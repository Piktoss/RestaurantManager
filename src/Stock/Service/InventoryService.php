<?php

declare(strict_types=1);

namespace App\Stock\Service;

use App\Auth\Entity\User;
use App\Shared\Enum\Capability;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use App\Stock\Entity\Inventory;
use App\Stock\Entity\InventoryItem;
use App\Stock\Enum\InventoryStatus;
use App\Stock\Enum\StockMovementType;
use App\Stock\Repository\InventoryRepository;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class InventoryService
{
    public function __construct(
        private EntityManagerInterface $em,
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private InventoryRepository $inventories,
        private StockService $stock,
        private ClockInterface $clock,
    ) {
    }

    /** @param list<int> $ingredientIds */
    public function create(User $actor, array $ingredientIds): Inventory
    {
        return $this->transactions->run($actor, Capability::Inventory, function (User $fresh) use ($ingredientIds): Inventory {
            if ($ingredientIds === [] || count(array_unique($ingredientIds, SORT_REGULAR)) !== count($ingredientIds)) {
                throw new BusinessRuleViolation('An inventory needs distinct ingredient identifiers.');
            }
            $ingredients = $this->locks->ingredients($ingredientIds);
            $inventory = new Inventory($fresh, 'INV-'.bin2hex(random_bytes(12)), InventoryStatus::Draft, $this->clock->now()->setTimezone(new DateTimeZone('UTC')));
            $this->em->persist($inventory);
            foreach ($ingredients as $ingredient) {
                $this->em->persist(new InventoryItem($inventory, $ingredient, $ingredient->stockQuantity));
            }

            return $inventory;
        });
    }

    public function count(User $actor, int $inventoryId, int $ingredientId, string $count): InventoryItem
    {
        return $this->transactions->run($actor, Capability::Inventory, function () use ($inventoryId, $ingredientId, $count): InventoryItem {
            $inventory = $this->draft($inventoryId);
            foreach ($this->inventories->lines($inventoryId) as $line) {
                if ($line->ingredient->getId() === $ingredientId) {
                    $line = $this->locks->get(InventoryItem::class, $line->getId());
                    $line->countedQuantity = Decimal::quantity($count, false);

                    return $line;
                }
            }
            throw new BusinessRuleViolation('The ingredient is not included in this inventory.');
        });
    }

    /** @return array<int, ?string> NULL identifies an uncounted line. */
    public function preview(User $actor, int $inventoryId): array
    {
        return $this->transactions->run($actor, Capability::Inventory, function () use ($inventoryId): array {
            $this->locks->get(Inventory::class, $inventoryId);
            $discrepancies = [];
            foreach ($this->inventories->lines($inventoryId) as $line) {
                $discrepancies[$line->ingredient->getId()] = $line->countedQuantity === null ? null
                    : Decimal::storage(Decimal::sub($line->countedQuantity, $line->expectedQuantity), 20, 3);
            }

            return $discrepancies;
        });
    }

    public function refresh(User $actor, int $inventoryId): Inventory
    {
        return $this->transactions->run($actor, Capability::Inventory, function () use ($inventoryId): Inventory {
            $inventory = $this->draft($inventoryId);
            $lines = $this->inventories->lines($inventoryId);
            $ingredients = $this->locks->ingredients(array_map(static fn (InventoryItem $line): int => $line->ingredient->getId(), $lines));
            foreach ($lines as $line) {
                $line->expectedQuantity = $ingredients[$line->ingredient->getId()]->stockQuantity;
                $line->countedQuantity = null;
            }
            $inventory->createdAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

            return $inventory;
        });
    }

    public function validate(User $actor, int $inventoryId): Inventory
    {
        return $this->transactions->run($actor, Capability::Inventory, function () use ($inventoryId): Inventory {
            $inventory = $this->draft($inventoryId);
            $lines = $this->inventories->lines($inventoryId);
            if ($lines === []) {
                throw new BusinessRuleViolation('An inventory needs at least one counted line.');
            }
            $ingredients = $this->locks->ingredients(array_map(static fn (InventoryItem $line): int => $line->ingredient->getId(), $lines));
            // Validate every line before posting any physical adjustment.
            foreach ($lines as $line) {
                $ingredient = $ingredients[$line->ingredient->getId()];
                if ($line->countedQuantity === null) {
                    throw new BusinessRuleViolation('Every included ingredient must be counted, including explicit zero.');
                }
                Decimal::quantity($line->countedQuantity, false);
                if ($this->inventories->movementSince($ingredient->getId(), $inventory->createdAt)
                    || Decimal::compare($ingredient->stockQuantity, $line->expectedQuantity) !== 0) {
                    throw new BusinessRuleViolation('Intervening or same-second movement: refresh the snapshot and recount.');
                }
                if (Decimal::compare($line->countedQuantity, $ingredient->reservedQuantity) < 0) {
                    throw new BusinessRuleViolation('Resolve outstanding reservations before accepting a lower physical count.');
                }
            }
            foreach ($lines as $line) {
                $ingredient = $ingredients[$line->ingredient->getId()];
                $delta = Decimal::sub($line->countedQuantity, $line->expectedQuantity);
                if (Decimal::compare($delta, '0') > 0) {
                    $this->stock->increase($ingredient, $delta, Decimal::mul($delta, $ingredient->unitCost),
                        StockMovementType::InventoryAdjustment, $line, 'Physical inventory '.$inventory->reference);
                } elseif (Decimal::compare($delta, '0') < 0) {
                    $this->stock->decrease($ingredient, Decimal::sub('0', $delta), StockMovementType::InventoryAdjustment, $line, 'Physical inventory '.$inventory->reference);
                }
            }
            $inventory->status = InventoryStatus::Validated;
            $inventory->validatedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

            return $inventory;
        });
    }

    private function draft(int $id): Inventory
    {
        $inventory = $this->locks->get(Inventory::class, $id);
        if ($inventory->status !== InventoryStatus::Draft) {
            throw new BusinessRuleViolation('This inventory is already validated and immutable.');
        }

        return $inventory;
    }
}
