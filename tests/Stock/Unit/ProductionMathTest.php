<?php

declare(strict_types=1);

namespace App\Tests\Stock\Unit;

use App\Shared\Exception\BusinessRuleViolation;
use App\Stock\Service\ProductionMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProductionMathTest extends TestCase
{
    public function testRequirementsScaleDirectComponentsByPlannedYield(): void
    {
        self::assertSame([1 => '31.375', 2 => '0.500'], ProductionMath::requirements([1 => '125.5', 2 => '2'], '250', '1000'));
        self::assertSame([1 => '2.000'], ProductionMath::requirements([1 => '1'], '2000', '1000'));
    }

    public function testInputCostKeepsEveryQuantityAndUnitCostDecimalBeforeStorage(): void
    {
        self::assertSame('0.999999991', ProductionMath::totalCost([1 => '0.1', 2 => '3'], [1 => '0.00000001', 2 => '0.33333333']));
        self::assertSame('0', ProductionMath::totalCost([1 => '10'], [1 => '0']));
    }

    #[DataProvider('outputCosts')]
    public function testActualYieldDeterminesUnitCost(string $cost, string $actual, string $expected): void
    {
        self::assertSame($expected, ProductionMath::outputCost($cost, $actual));
    }

    public static function outputCosts(): iterable
    {
        yield ['100', '100', '1.00000000'];
        yield ['100', '80', '1.25000000'];
        yield ['1', '3', '0.33333333'];
        yield ['0', '1', '0.00000000'];
    }

    #[DataProvider('invalidScaling')]
    public function testInvalidAndDisappearingProductionRequirementsAreRejected(array $components, string $planned, string $yield): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProductionMath::requirements($components, $planned, $yield);
    }

    public static function invalidScaling(): iterable
    {
        yield [[1 => '1'], '0', '1'];
        yield [[1 => '1'], '-1', '1'];
        yield [[1 => '1'], '1', '0'];
        yield [[1 => '0'], '1', '1'];
        yield [[1 => '-1'], '1', '1'];
        yield [[1 => '0.001'], '0.001', '1000'];
    }

    public function testPositiveOutputValueCannotRoundToFreeStock(): void
    {
        $this->expectException(BusinessRuleViolation::class);
        ProductionMath::outputCost('0.01', '1000000000');
    }

    public function testEveryDirectComponentRequiresAValuation(): void
    {
        $this->expectException(BusinessRuleViolation::class);
        ProductionMath::totalCost([1 => '1', 2 => '2'], [1 => '0.1']);
    }

    public function testProductionCannotHaveAnEmptyRecipe(): void
    {
        $this->expectException(BusinessRuleViolation::class);
        ProductionMath::requirements([], '1', '1');
    }

    #[DataProvider('invalidActualYields')]
    public function testActualYieldMustBePositive(string $actual): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProductionMath::outputCost('1', $actual);
    }

    public static function invalidActualYields(): iterable
    {
        yield ['0'];
        yield ['-1'];
        yield ['0.0001'];
    }
}
