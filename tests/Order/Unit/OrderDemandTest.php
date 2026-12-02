<?php

declare(strict_types=1);

namespace App\Tests\Order\Unit;

use App\Order\Service\OrderDemand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderDemandTest extends TestCase
{
    public function testSharedIngredientNeedsAreCombinedExactlyAcrossDishes(): void
    {
        $demand = OrderDemand::aggregate([
            [2 => '1.250', 1 => '0.125'],
            [2 => '2.375', 3 => '0.001'],
            [1 => '0.100'],
        ]);
        ksort($demand, SORT_NUMERIC);
        self::assertSame([1 => '0.225', 2 => '3.625', 3 => '0.001'], $demand);
    }

    public function testPortionsScaleTheDirectRecipeWithoutRoundingIntermediateFractions(): void
    {
        self::assertSame([1 => '0.375', 2 => '3.600'], OrderDemand::forPortions([1 => '0.125', 2 => '1.200'], 3));
        self::assertSame([1 => '2147483.647'], OrderDemand::forPortions([1 => '0.001'], 2147483647));
    }

    #[DataProvider('invalidPortions')]
    public function testPortionCountMustFitAPositiveDatabaseInteger(int $quantity): void
    {
        $this->expectException(\InvalidArgumentException::class);
        OrderDemand::forPortions([1 => '1.000'], $quantity);
    }

    public static function invalidPortions(): iterable
    {
        yield [0];
        yield [-1];
        yield [2147483648];
    }

    #[DataProvider('invalidRequirements')]
    public function testNonpositiveRequirementsCannotBeAggregated(string $quantity): void
    {
        $this->expectException(\InvalidArgumentException::class);
        OrderDemand::aggregate([[1 => $quantity]]);
    }

    public static function invalidRequirements(): iterable
    {
        yield ['0'];
        yield ['-0.001'];
        yield ['0.0001'];
    }

    public function testPortionRequirementsCannotOverflowQuantityPrecision(): void
    {
        $this->expectException(\OverflowException::class);
        OrderDemand::forPortions([1 => '99999999999999999.999'], 2);
    }
}
