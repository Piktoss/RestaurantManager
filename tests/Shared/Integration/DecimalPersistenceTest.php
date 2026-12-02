<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration;

use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Shared\Enum\Unit;
use App\Shared\Service\Decimal;
use App\Tests\Shared\Support\BusinessTestCase;

final class DecimalPersistenceTest extends BusinessTestCase
{
    public function testQuantitiesAndPerGramCostsRoundTripWithoutBinaryFloats(): void
    {
        $ingredient = new Ingredient('Exact', IngredientType::Raw, Unit::Gram,
            stockQuantity: Decimal::quantity('99999999999999999.999'),
            minimumStock: Decimal::quantity(Decimal::add('0.1', '0.2')),
            unitCost: Decimal::cost('0.000000015'),
        );
        $this->save($ingredient);
        $id = $ingredient->getId();
        $this->em()->clear();
        $stored = $this->em()->find(Ingredient::class, $id);
        self::assertSame('99999999999999999.999', $stored->stockQuantity);
        self::assertSame('0.300', $stored->minimumStock);
        self::assertSame('0.00000002', $stored->unitCost);
        self::assertSame('0.300', $this->db()->fetchOne('SELECT minimum_stock FROM ingredient WHERE id = ?', [$id]));
    }
}
