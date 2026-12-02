<?php

declare(strict_types=1);

namespace App\Tests\Menu\Unit;

use App\Menu\Service\PricingCalculator;
use App\Menu\Service\FoodCostCalculator;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\Decimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PricingCalculatorTest extends TestCase
{
    #[DataProvider('suggestions')]
    public function testMarginFormulaUsesPercentagePointsAndFinalMadRounding(string $cost, string $margin, string $price): void
    {
        self::assertSame($price, PricingCalculator::suggest($cost, $margin));
    }

    public static function suggestions(): iterable
    {
        yield ['40', '60', '100.00'];
        yield ['10', '0', '10.00'];
        yield ['10', '33.3333', '15.00'];
        yield ['0.0025', '50', '0.01'];
        yield ['0', '60', '0.00'];
        yield ['0.3', '60', '0.75'];
    }

    public function testNearOneHundredPercentMarginUsesExactCostRatherThanRoundedCache(): void
    {
        $exact = '1.0000000099';
        self::assertSame('500000.00', PricingCalculator::suggest($exact, '99.9998'));
        // This is the measurable cent error caused by premature eight-place rounding.
        self::assertSame('500000.01', PricingCalculator::suggest(Decimal::cost($exact), '99.9998'));
    }

    public function testNormalMarginAlsoAvoidsDoubleRoundingAtTheCurrencyBoundary(): void
    {
        $estimate = FoodCostCalculator::calculate([1 => ['quantity' => '999.999', 'unitCost' => '0.04000204']]);
        self::assertSame('40.00199999796', $estimate->exactCost);
        self::assertSame('100.00', PricingCalculator::suggest($estimate->exactCost, '60'));
        self::assertSame('100.01', PricingCalculator::suggest(Decimal::cost($estimate->exactCost), '60'));
    }

    #[DataProvider('invalidMargins')]
    public function testMarginsAtOrRoundingToOneHundredPercentAreRejected(string $margin): void
    {
        $this->expectException(BusinessRuleViolation::class);
        PricingCalculator::suggest('1', $margin);
    }

    public static function invalidMargins(): iterable
    {
        yield ['100'];
        yield ['100.0001'];
        yield ['99.99999'];
    }

    #[DataProvider('invalidDecimalInputs')]
    public function testNegativeAndMalformedPriceInputsAreRejected(string $cost, string $margin): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PricingCalculator::suggest($cost, $margin);
    }

    public static function invalidDecimalInputs(): iterable
    {
        yield ['-1', '60'];
        yield ['-0.000000001', '60'];
        yield ['1', '-1'];
        yield ['1', '-0.00001'];
        yield ['1e3', '60'];
        yield ['1', 'NaN'];
    }

    public function testSuggestedPriceCannotOverflowTheExistingMoneyPrecision(): void
    {
        $this->expectException(\OverflowException::class);
        PricingCalculator::suggest('1000000000000000000', '0');
    }

    #[DataProvider('marginPercentages')]
    public function testGrossFoodMarginSupportsLossesAndZeroRevenue(string $cost, string $price, ?string $expected): void
    {
        self::assertSame($expected, PricingCalculator::marginPercent($cost, $price));
    }

    public static function marginPercentages(): iterable
    {
        yield ['40', '100', '60.0000'];
        yield ['120', '100', '-20.0000'];
        yield ['0', '100', '100.0000'];
        yield ['1', '3', '66.6667'];
        yield ['100.00005', '100', '-0.0001'];
        yield ['99.99995', '100', '0.0001'];
        yield ['1', '0', null];
        yield ['0', '0', null];
    }
}
