<?php

declare(strict_types=1);

namespace App\Stock\Service;

use App\Auth\Entity\User;
use App\Menu\Entity\Ingredient;
use App\Shared\Enum\Capability;
use App\Shared\Enum\Unit;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\EntityLock;
use App\Shared\Service\UnitConverter;
use App\Stock\Enum\StockMovementType;

final readonly class WasteService
{
    public function __construct(
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private UnitConverter $units,
        private StockService $stock,
    ) {
    }

    public function declare(User $actor, int $ingredientId, string $quantity, Unit|string $inputUnit, string $reason): int
    {
        return $this->transactions->run($actor, Capability::Waste, function () use ($ingredientId, $quantity, $inputUnit, $reason): int {
            $ingredient = $this->locks->get(Ingredient::class, $ingredientId);
            $quantity = $this->units->toCanonical($quantity, $inputUnit, $ingredient->unit);

            return $this->stock->decrease($ingredient, $quantity, StockMovementType::Waste, null, $reason)->getId();
        });
    }
}
