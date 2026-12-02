<?php

declare(strict_types=1);

namespace App\Shared\Service;

use App\Shared\Enum\Unit;

/** Display units do not extend the persisted canonical Unit enum. */
final class UnitConverter
{
    /** Pure conversion preserves precision and permits signed adjustment values. */
    public function convert(string $quantity, Unit|string $from, Unit|string $to): string
    {
        [$fromDimension, $fromFactor] = $this->definition($from);
        [$toDimension, $toFactor] = $this->definition($to);
        if ($fromDimension !== $toDimension) {
            throw new \InvalidArgumentException('Units from different dimensions cannot be converted.');
        }

        $canonical = Decimal::mul($quantity, $fromFactor);

        // Both factors are powers of ten: multiplication keeps conversion exact.
        return $toFactor === '1' ? $canonical : Decimal::mul($canonical, '0.001');
    }

    public function toCanonical(string $quantity, Unit|string $from, Unit $expected, bool $positive = true): string
    {
        return Decimal::quantity($this->convert($quantity, $from, $expected), $positive);
    }

    /** @return array{string, string} */
    private function definition(Unit|string $unit): array
    {
        $unit = $unit instanceof Unit ? $unit->value : $unit;

        return match ($unit) {
            'g' => ['mass', '1'],
            'kg' => ['mass', '1000'],
            'ml' => ['volume', '1'],
            'l' => ['volume', '1000'],
            'piece' => ['count', '1'],
            default => throw new \InvalidArgumentException('Unsupported measurement unit.'),
        };
    }
}
