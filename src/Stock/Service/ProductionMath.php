<?php

declare(strict_types=1);

namespace App\Stock\Service;

use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\Decimal;

final class ProductionMath
{
    /** @param array<int, string> $components @return array<int, string> */
    public static function requirements(array $components, string $planned, string $yield): array
    {
        $planned = Decimal::quantity($planned);
        $yield = Decimal::quantity($yield);
        if ($components === []) {
            throw new BusinessRuleViolation('Production requires direct components.');
        }
        $requirements = [];
        foreach ($components as $id => $quantity) {
            $requirements[$id] = Decimal::quantity(Decimal::div(Decimal::mul(Decimal::quantity($quantity), $planned), $yield));
        }
        ksort($requirements, SORT_NUMERIC);

        return $requirements;
    }

    public static function totalCost(array $requirements, array $costs): string
    {
        $total = '0';
        foreach ($requirements as $id => $quantity) {
            if (!isset($costs[$id])) {
                throw new BusinessRuleViolation('A component valuation is required.');
            }
            $total = Decimal::add($total, Decimal::mul(Decimal::quantity($quantity), Decimal::cost($costs[$id])));
        }

        return $total;
    }

    public static function outputCost(string $totalCost, string $actual): string
    {
        $totalCost = Decimal::nonNegative($totalCost);
        $cost = Decimal::cost(Decimal::div($totalCost, Decimal::quantity($actual)));
        if (Decimal::compare($totalCost, '0') > 0 && Decimal::compare($cost, '0') === 0) {
            throw new BusinessRuleViolation('The production valuation cannot be represented at eight decimals.');
        }

        return $cost;
    }
}
