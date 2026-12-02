<?php

declare(strict_types=1);

namespace App\Menu\Service;

use App\Menu\Repository\CatalogViewRepository;

/** Presentation assembly delegates all calculations to Plan 04 calculators. Manager routes only. */
final readonly class PricingView
{
    public function __construct(private CatalogViewRepository $catalog)
    {
    }

    public function forDishes(array $dishes): array
    {
        $rows = $this->catalog->costingRows(array_column($dishes, 'id'));
        $rules = $this->catalog->pricingRules();
        $results = [];
        foreach ($dishes as $dish) {
            $estimate = FoodCostCalculator::calculate($rows[$dish['id']] ?? []);
            $known = $estimate->known();
            $results[$dish['id']] = [
                'cost' => $estimate->exactCost,
                'suggestion' => $known && isset($rules[$dish['category']]) ? PricingCalculator::suggest($estimate->exactCost, $rules[$dish['category']]) : null,
                'margin' => $known ? PricingCalculator::marginPercent($estimate->exactCost, $dish['selling_price']) : null,
            ];
        }

        return $results;
    }
}
