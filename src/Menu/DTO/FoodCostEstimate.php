<?php

declare(strict_types=1);

namespace App\Menu\DTO;

/** Current valuation is explicit; a cached Dish.cost cannot represent unknown cost. */
final readonly class FoodCostEstimate
{
    /** @param list<int> $unknownIngredientIds */
    public function __construct(public ?string $exactCost, public array $unknownIngredientIds = [])
    {
    }

    public function known(): bool
    {
        return $this->exactCost !== null;
    }
}
