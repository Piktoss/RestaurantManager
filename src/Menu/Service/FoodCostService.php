<?php

declare(strict_types=1);

namespace App\Menu\Service;

use App\Menu\DTO\FoodCostEstimate;
use App\Menu\Entity\Dish;
use App\Menu\Repository\MenuRepository;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use App\Stock\Repository\StockRepository;

/** Internal collaborator. Orchestrators flush recipes/valuations before refreshing. */
final readonly class FoodCostService
{
    public function __construct(
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private MenuRepository $menus,
        private StockRepository $stock,
    ) {
    }

    public function estimate(int $dishId): FoodCostEstimate
    {
        $this->transactions->assertActive();
        $this->locks->get(Dish::class, $dishId);
        $ingredients = $this->menus->costRows($dishId);
        foreach ($ingredients as $id => &$ingredient) {
            // A positive last-known unit cost survives zero physical stock.
            // A zero value requires evidence of an actual incoming valuation.
            if (Decimal::compare($ingredient['unitCost'], '0') === 0 && !$this->stock->hasValuation($id)) {
                $ingredient['unitCost'] = null;
            }
        }
        unset($ingredient);

        return FoodCostCalculator::calculate($ingredients);
    }

    public function refreshDish(int $dishId): FoodCostEstimate
    {
        $estimate = $this->estimate($dishId);
        if ($estimate->known()) {
            $this->locks->get(Dish::class, $dishId)->cost = Decimal::cost($estimate->exactCost);
        }
        // The nonnullable cache retains its last estimate when valuation is unknown.
        // All callers presenting current costs must use this typed result.
        return $estimate;
    }

    /** @param list<int> $ingredientIds */
    public function refreshForIngredients(array $ingredientIds): void
    {
        $this->transactions->assertActive();
        foreach ($this->menus->dishIdsForIngredients($ingredientIds) as $dishId) {
            $this->refreshDish($dishId);
        }
    }

    /** @return array<int, FoodCostEstimate> */
    public function refreshAll(): array
    {
        $this->transactions->assertActive();
        $estimates = [];
        foreach ($this->menus->allDishIds() as $dishId) {
            $estimates[$dishId] = $this->refreshDish($dishId);
        }

        return $estimates;
    }
}
