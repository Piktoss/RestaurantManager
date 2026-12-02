<?php

declare(strict_types=1);

namespace App\Shared\DataFixtures;

/** Exact, half-up decimal calculations for demonstration fixtures only. */
final class FixtureDecimal
{
    public static function round(string $value, int $scale): string
    {
        $half = '0.'.str_repeat('0', $scale).'5';

        return bccomp($value, '0', 20) < 0
            ? bcsub($value, $half, $scale)
            : bcadd($value, $half, $scale);
    }

    public static function divide(string $numerator, string $denominator, int $scale = 8): string
    {
        return self::round(bcdiv($numerator, $denominator, 20), $scale);
    }

    public static function weightedCost(
        string $stock,
        string $unitCost,
        string $received,
        string $receivedValue,
    ): string {
        return self::divide(
            bcadd(bcmul($stock, $unitCost, 20), $receivedValue, 20),
            bcadd($stock, $received, 3),
        );
    }
}
