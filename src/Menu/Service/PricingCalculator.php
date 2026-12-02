<?php

declare(strict_types=1);

namespace App\Menu\Service;

use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\Decimal;

final class PricingCalculator
{
    /** Use the exact current direct-food-cost sum and round once to MAD cents. */
    public static function suggest(string $exactCost, string $targetMargin): string
    {
        $exactCost = Decimal::nonNegative($exactCost);
        $margin = Decimal::storage(Decimal::nonNegative($targetMargin), 7, 4);
        if (Decimal::compare($margin, '100') >= 0) {
            throw new BusinessRuleViolation('Target food margin must be below 100 percent.');
        }

        return Decimal::money(Decimal::div($exactCost, Decimal::sub('1', Decimal::div($margin, '100'))));
    }

    /** Gross food margin, not net profit; zero revenue has no defined percentage. */
    public static function marginPercent(string $cost, string $price): ?string
    {
        $cost = Decimal::nonNegative($cost);
        $price = Decimal::money($price);
        if (Decimal::compare($price, '0') === 0) {
            return null;
        }

        return Decimal::round(Decimal::mul(Decimal::div(Decimal::sub($price, $cost), $price), '100'), 4);
    }
}
