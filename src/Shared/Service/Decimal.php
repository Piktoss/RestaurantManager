<?php

declare(strict_types=1);

namespace App\Shared\Service;

/** Exact decimal arithmetic; only storage boundaries round, half away from zero. */
final class Decimal
{
    public const DIVISION_SCALE = 48;

    private const MAX_INPUT_LENGTH = 256;
    private const MAX_SCALE = 256;

    /** Validate plain decimal notation and return its canonical spelling. */
    public static function validate(string $value): string
    {
        if (strlen($value) > self::MAX_INPUT_LENGTH || preg_match('/^-?\d+(?:\.\d+)?$/D', $value) !== 1) {
            throw new \InvalidArgumentException('A decimal string in plain notation is required.');
        }

        return self::normalize($value);
    }

    public static function add(string $left, string $right): string
    {
        $left = self::validate($left);
        $right = self::validate($right);

        return self::normalize(bcadd($left, $right, max(self::scale($left), self::scale($right))));
    }

    public static function sub(string $left, string $right): string
    {
        $left = self::validate($left);
        $right = self::validate($right);

        return self::normalize(bcsub($left, $right, max(self::scale($left), self::scale($right))));
    }

    public static function mul(string $left, string $right): string
    {
        $left = self::validate($left);
        $right = self::validate($right);

        return self::normalize(bcmul($left, $right, self::scale($left) + self::scale($right)));
    }

    /** Division retains guard digits; callers round once at their storage boundary. */
    public static function div(string $numerator, string $denominator, int $scale = self::DIVISION_SCALE): string
    {
        $numerator = self::validate($numerator);
        $denominator = self::validate($denominator);
        self::requireScale($scale);
        if ($denominator === '0') {
            throw new \DivisionByZeroError('A decimal denominator cannot be zero.');
        }

        return self::normalize(bcdiv($numerator, $denominator, $scale));
    }

    public static function compare(string $left, string $right): int
    {
        $left = self::validate($left);
        $right = self::validate($right);

        return bccomp($left, $right, max(self::scale($left), self::scale($right)));
    }

    /** Fixed-scale half-away-from-zero rounding, including signed adjustments. */
    public static function round(string $value, int $scale): string
    {
        $value = self::validate($value);
        self::requireScale($scale);
        $half = '0.' . str_repeat('0', $scale) . '5';
        $rounded = str_starts_with($value, '-')
            ? bcsub($value, $half, $scale)
            : bcadd($value, $half, $scale);

        // A negative amount that rounds to zero must never expose negative zero.
        return bccomp($rounded, '0', $scale) === 0
            ? '0' . ($scale > 0 ? '.' . str_repeat('0', $scale) : '')
            : $rounded;
    }

    /** Round and check PostgreSQL numeric(precision, scale), including carry overflow. */
    public static function storage(string $value, int $precision, int $scale): string
    {
        if ($precision < 1 || $precision > self::MAX_SCALE || $scale < 0 || $scale > $precision) {
            throw new \InvalidArgumentException('Invalid decimal storage precision or scale.');
        }
        $rounded = self::round($value, $scale);
        $integer = ltrim(explode('.', $rounded, 2)[0], '-0');
        if (strlen($integer) > $precision - $scale) {
            throw new \OverflowException('The decimal value exceeds the database precision.');
        }

        return $rounded;
    }

    /** Canonical g/ml/piece quantities; fractional pieces are supported to 0.001. */
    public static function quantity(string $value, bool $positive = true): string
    {
        $value = self::nonNegative($value);
        $quantity = self::storage($value, 20, 3);
        if ($positive && self::compare($quantity, '0') <= 0) {
            throw new \InvalidArgumentException('A positive quantity at storage precision is required.');
        }

        return $quantity;
    }

    public static function cost(string $value): string
    {
        return self::storage(self::nonNegative($value), 20, 8);
    }

    public static function money(string $value): string
    {
        return self::storage(self::nonNegative($value), 20, 2);
    }

    public static function nonNegative(string $value): string
    {
        $value = self::validate($value);
        if (str_starts_with($value, '-')) {
            throw new \InvalidArgumentException('A nonnegative decimal value is required.');
        }

        return $value;
    }

    private static function scale(string $value): int
    {
        $point = strpos($value, '.');

        return $point === false ? 0 : strlen($value) - $point - 1;
    }

    private static function requireScale(int $scale): void
    {
        if ($scale < 0 || $scale > self::MAX_SCALE) {
            throw new \InvalidArgumentException('Decimal scale must be between 0 and 256.');
        }
    }

    private static function normalize(string $value): string
    {
        $negative = str_starts_with($value, '-');
        $parts = explode('.', ltrim($value, '-'), 2);
        $integer = ltrim($parts[0], '0');
        $fraction = rtrim($parts[1] ?? '', '0');
        $normalized = ($integer === '' ? '0' : $integer) . ($fraction === '' ? '' : '.' . $fraction);

        return $negative && $normalized !== '0' ? '-' . $normalized : $normalized;
    }
}
