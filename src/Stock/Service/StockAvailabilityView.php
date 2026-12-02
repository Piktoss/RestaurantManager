<?php

declare(strict_types=1);

namespace App\Stock\Service;

use App\Menu\Repository\CatalogViewRepository;
use App\Shared\Enum\Unit;
use App\Shared\Service\Decimal;
use App\Shared\Service\UnitConverter;

/** Read-only input feedback using the existing conversion/arithmetic contracts. */
final readonly class StockAvailabilityView
{
    public function __construct(private CatalogViewRepository $catalog, private UnitConverter $units)
    {
    }

    public function read(int $id, string $quantity = '', string $unit = ''): array
    {
        $ingredient = $this->catalog->ingredient($id);
        $exceeds = false;
        if ($quantity !== '' && $unit !== '') {
            $canonical = $this->units->toCanonical(str_replace(',', '.', $quantity), $unit, Unit::from($ingredient['unit']));
            $exceeds = Decimal::compare($canonical, $ingredient['available_quantity']) > 0;
        }

        return [
            'name' => $ingredient['name'], 'available' => $ingredient['available_quantity'],
            'reserved' => $ingredient['reserved_quantity'], 'unit' => $ingredient['unit'], 'exceeds' => $exceeds,
        ];
    }
}
