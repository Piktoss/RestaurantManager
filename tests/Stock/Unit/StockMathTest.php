<?php

declare(strict_types=1);

namespace App\Tests\Stock\Unit;

use App\Stock\Service\StockMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StockMathTest extends TestCase
{
    #[DataProvider('weightedAverages')]
    public function testWeightedAverageUsesExactIncomingValueAndCurrentPhysicalBalance(string $oldQuantity, string $oldCost, string $addedQuantity, string $incomingValue, string $expected): void
    {
        self::assertSame($expected, StockMath::weightedAverage($oldQuantity, $oldCost, $addedQuantity, $incomingValue));
    }

    public static function weightedAverages(): iterable
    {
        yield 'empty-stock' => ['0', '999', '100', '12.5', '0.12500000'];
        yield 'weighted' => ['100', '0.1', '200', '40', '0.16666667'];
        yield 'high-precision' => ['3', '0.33333333', '2', '0.24691356', '0.24938271'];
        yield 'known-free-receipt' => ['0', '0', '100', '0', '0.00000000'];
        yield 'small-base-cost' => ['0', '0', '1000', '0.01', '0.00001000'];
        yield 'fractional-piece' => ['0.5', '4', '0.25', '2', '5.33333333'];
    }

    #[DataProvider('invalidValues')]
    public function testInvalidValuationInputsAreRejected(string $oldQuantity, string $oldCost, string $addedQuantity, string $incomingValue): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StockMath::weightedAverage($oldQuantity, $oldCost, $addedQuantity, $incomingValue);
    }

    public static function invalidValues(): iterable
    {
        yield ['-1', '1', '1', '1'];
        yield ['0', '-1', '1', '1'];
        yield ['0', '0', '0', '1'];
        yield ['0', '0', '-1', '1'];
        yield ['0', '0', '1', '-1'];
        yield ['0', '0', '0.0001', '1'];
    }

    public function testUnitCostOverflowIsRejected(): void
    {
        $this->expectException(\OverflowException::class);
        StockMath::weightedAverage('0', '0', '1', '1000000000000');
    }
}
