<?php

declare(strict_types=1);

namespace App\Order\Service;

use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\Decimal;

final class MenuPriceAllocator
{
    /** Largest-remainder cents; input category order breaks equal remainders. */
    public static function allocate(string $price, array $weights): array
    {
        $price = Decimal::money($price);
        if ($weights === []) {
            throw new BusinessRuleViolation('Menu revenue needs child allocations.');
        }
        $totalWeight = '0';
        foreach ($weights as &$weight) {
            $weight = Decimal::money($weight);
            $totalWeight = Decimal::add($totalWeight, $weight);
        }
        unset($weight);
        if (Decimal::compare($totalWeight, '0') === 0) {
            $weights = array_fill_keys(array_keys($weights), '1');
            $totalWeight = (string) count($weights);
        }
        $allocated = [];
        $remainders = [];
        $sum = '0';
        foreach ($weights as $key => $weight) {
            $numerator = Decimal::mul($price, $weight);
            $floor = Decimal::money(Decimal::div($numerator, $totalWeight, 2));
            $allocated[$key] = $floor;
            $sum = Decimal::add($sum, $floor);
            $remainders[$key] = Decimal::sub(Decimal::div($numerator, $totalWeight), $floor);
        }
        $keys = array_keys($weights);
        $positions = array_flip($keys);
        usort($keys, static fn ($left, $right): int => Decimal::compare($remainders[$right], $remainders[$left]) ?: $positions[$left] <=> $positions[$right]);
        // The residual is strictly below the child count; no money is cast to float.
        $cents = (int) Decimal::mul(Decimal::sub($price, $sum), '100');
        foreach (array_slice($keys, 0, $cents) as $key) {
            $allocated[$key] = Decimal::money(Decimal::add($allocated[$key], '0.01'));
        }

        return $allocated;
    }
}
