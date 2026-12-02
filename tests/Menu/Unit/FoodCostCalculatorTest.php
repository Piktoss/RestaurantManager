<?php

declare(strict_types=1);

namespace App\Tests\Menu\Unit;

use App\Menu\DTO\FoodCostEstimate;
use App\Menu\Service\FoodCostCalculator;
use App\Shared\Exception\BusinessRuleViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FoodCostCalculatorTest extends TestCase
{
    public function testDirectQuantitiesUseActualUnitValuationWithExactIntermediatePrecision(): void
    {
        $estimate = FoodCostCalculator::calculate([
            1 => ['quantity' => '1', 'unitCost' => '1.00000000'],
            2 => ['quantity' => '0.990', 'unitCost' => '0.00000001'],
        ]);
        self::assertTrue($estimate->known());
        self::assertSame('1.0000000099', $estimate->exactCost);
        self::assertSame([], $estimate->unknownIngredientIds);
        self::assertTrue((new \ReflectionClass($estimate))->isReadOnly());
    }

    public function testPreparedIngredientUsesItsActualStockValuationAsADirectInput(): void
    {
        $estimate = FoodCostCalculator::calculate([
            10 => ['quantity' => '200', 'unitCost' => '0.01250000'],
            20 => ['quantity' => '100', 'unitCost' => '0.10000000'],
        ]);
        self::assertSame('12.5', $estimate->exactCost);
    }

    public function testUnknownValuationIsDifferentFromGenuinelyFreeFood(): void
    {
        $free = FoodCostCalculator::calculate([1 => ['quantity' => '100', 'unitCost' => '0']]);
        self::assertTrue($free->known());
        self::assertSame('0', $free->exactCost);
        $unknown = FoodCostCalculator::calculate([
            5 => ['quantity' => '100', 'unitCost' => null],
            2 => ['quantity' => '1', 'unitCost' => '100'],
            1 => ['quantity' => '2', 'unitCost' => null],
        ]);
        self::assertFalse($unknown->known());
        self::assertNull($unknown->exactCost);
        self::assertSame([1, 5], $unknown->unknownIngredientIds);
    }

    public function testEmptyRecipeIsUnknownRatherThanFree(): void
    {
        $estimate = FoodCostCalculator::calculate([]);
        self::assertInstanceOf(FoodCostEstimate::class, $estimate);
        self::assertFalse($estimate->known());
        self::assertNull($estimate->exactCost);
        self::assertSame([], $estimate->unknownIngredientIds);
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidQuantitiesOrUnitCostsAreRejected(string $quantity, ?string $unitCost): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FoodCostCalculator::calculate([1 => ['quantity' => $quantity, 'unitCost' => $unitCost]]);
    }

    public static function invalidInputs(): iterable
    {
        yield ['0', '1'];
        yield ['-1', '1'];
        yield ['0.0001', '1'];
        yield ['1e3', '1'];
        yield ['0', null];
        yield ['1', '-1'];
    }

    public function testPositiveUnrepresentableUnitValuationCannotBecomeFree(): void
    {
        $this->expectException(BusinessRuleViolation::class);
        FoodCostCalculator::calculate([1 => ['quantity' => '1000', 'unitCost' => '0.000000001']]);
    }
}
