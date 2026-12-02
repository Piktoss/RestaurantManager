<?php

declare(strict_types=1);

namespace App\Stock\Service;

use App\Shared\Service\Decimal;
use App\Shared\Exception\BusinessRuleViolation;

final class StockMath
{
    public static function weightedAverage(string $oldQuantity, string $oldCost, string $incomingQuantity, string $incomingValue): string
    {
        $oldQuantity = Decimal::quantity($oldQuantity, false);
        $oldCost = Decimal::cost($oldCost);
        $incomingQuantity = Decimal::quantity($incomingQuantity);
        $incomingValue = Decimal::nonNegative($incomingValue);
        $totalQuantity = Decimal::quantity(Decimal::add($oldQuantity, $incomingQuantity));

        $value = Decimal::add(Decimal::mul($oldQuantity, $oldCost), $incomingValue);
        $cost = Decimal::cost(Decimal::div($value, $totalQuantity));
        if (Decimal::compare($value, '0') > 0 && Decimal::compare($cost, '0') === 0) {
            throw new BusinessRuleViolation('The weighted per-unit valuation cannot be represented at eight decimals.');
        }

        return $cost;
    }
}
