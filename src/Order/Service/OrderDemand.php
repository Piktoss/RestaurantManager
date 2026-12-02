<?php

declare(strict_types=1);

namespace App\Order\Service;

use App\Shared\Service\Decimal;

final class OrderDemand
{
    public static function forPortions(array $recipe, int $quantity): array
    {
        if ($quantity < 1 || $quantity > 2147483647) {
            throw new \InvalidArgumentException('A positive PostgreSQL integer portion quantity is required.');
        }
        $requirements = [];
        foreach ($recipe as $id => $perPortion) {
            $requirements[$id] = Decimal::quantity(Decimal::mul(Decimal::quantity($perPortion), (string) $quantity));
        }
        ksort($requirements, SORT_NUMERIC);

        return $requirements;
    }

    /** @param list<array<int, string>> $needs @return array<int, string> */
    public static function aggregate(array $needs): array
    {
        $total = [];
        foreach ($needs as $requirements) {
            foreach ($requirements as $id => $quantity) {
                $total[$id] = Decimal::quantity(Decimal::add($total[$id] ?? '0', Decimal::quantity($quantity)));
            }
        }
        ksort($total, SORT_NUMERIC);

        return $total;
    }
}
