<?php

declare(strict_types=1);

namespace App\Menu\Service;

use App\Menu\DTO\FoodCostEstimate;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\Decimal;

final class FoodCostCalculator
{
    /** @param array<int, array{quantity: string, unitCost: ?string}> $ingredients */
    public static function calculate(array $ingredients): FoodCostEstimate
    {
        if ($ingredients === []) {
            return new FoodCostEstimate(null);
        }
        $total = '0';
        $unknown = [];
        foreach ($ingredients as $id => $ingredient) {
            $quantity = Decimal::quantity($ingredient['quantity']);
            if ($ingredient['unitCost'] === null) {
                $unknown[] = $id;
                continue;
            }
            $unitCost = Decimal::cost($ingredient['unitCost']);
            if (Decimal::compare($ingredient['unitCost'], '0') > 0 && Decimal::compare($unitCost, '0') === 0) {
                throw new BusinessRuleViolation('An ingredient unit valuation cannot disappear at storage precision.');
            }
            $total = Decimal::add($total, Decimal::mul($quantity, $unitCost));
        }
        sort($unknown, SORT_NUMERIC);

        return new FoodCostEstimate($unknown === [] ? $total : null, $unknown);
    }
}
