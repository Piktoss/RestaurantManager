<?php

declare(strict_types=1);

namespace App\Tests\Order\Unit;

use App\Order\DTO\BillLine;
use App\Order\DTO\BillSelection;
use App\Order\Enum\BillLineType;
use App\Order\Service\BillMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BillMathTest extends TestCase
{
    public function testAComposedMenuIsChargedOnceWithItsSelectionsIncluded(): void
    {
        $menu = new BillLine(1, BillLineType::Menu, 'Menu snapshot', 1, '150.00', [
            new BillSelection('Starter snapshot'),
            new BillSelection('Main snapshot'),
            new BillSelection('Dessert snapshot'),
        ]);
        $standalone = new BillLine(2, BillLineType::Dish, 'Standalone snapshot', 1, '65.00');
        self::assertSame('215.00', BillMath::revenue([$menu, $standalone]));
        self::assertSame('150.00', $menu->lineTotal);
        self::assertCount(3, $menu->selections);
        self::assertSame('Main snapshot', $menu->selections[1]->dishName);
    }

    public function testStandaloneQuantitiesExtendTheirHistoricalUnitPriceExactly(): void
    {
        $line = new BillLine(1, BillLineType::Dish, 'Three portions', 3, '0.10');
        self::assertSame('0.30', $line->lineTotal);
        self::assertSame('0.30', BillMath::revenue([$line]));
        self::assertSame('0.00', BillMath::revenue([]));
    }

    public function testComputedBillTotalsCanExceedStoredUnitPricePrecision(): void
    {
        $dish = new BillLine(1, BillLineType::Dish, 'Large historical sale', 2, '999999999999999999.99');
        $menu = new BillLine(2, BillLineType::Menu, 'Additional menu', 1, '150.00');
        self::assertSame('1999999999999999999.98', $dish->lineTotal);
        self::assertSame('2000000000000000149.98', BillMath::revenue([$dish, $menu]));
        self::assertSame([
            'soldFoodCost' => '1000000000000000000.01',
            'grossFoodMargin' => '1000000000000000149.97',
            'grossFoodMarginPercent' => '50.0000',
        ], BillMath::financialTotals('2000000000000000149.98', '1000000000000000000.005'));
    }

    #[DataProvider('financialResults')]
    public function testGrossFoodResultsRoundOnlyAtTheFinalCurrencyBoundary(string $revenue, string $exactCost, array $expected): void
    {
        self::assertSame($expected, BillMath::financialTotals($revenue, $exactCost));
    }

    public static function financialResults(): iterable
    {
        yield 'ordinary margin' => ['215.00', '100.005', [
            'soldFoodCost' => '100.01', 'grossFoodMargin' => '114.99', 'grossFoodMarginPercent' => '53.4837',
        ]];
        yield 'negative gross food margin' => ['100.00', '120.005', [
            'soldFoodCost' => '120.01', 'grossFoodMargin' => '-20.01', 'grossFoodMarginPercent' => '-20.0100',
        ]];
        yield 'zero revenue and zero cost' => ['0.00', '0', [
            'soldFoodCost' => '0.00', 'grossFoodMargin' => '0.00', 'grossFoodMarginPercent' => null,
        ]];
        yield 'zero revenue with actual food cost' => ['0.00', '1.235', [
            'soldFoodCost' => '1.24', 'grossFoodMargin' => '-1.24', 'grossFoodMarginPercent' => null,
        ]];
        yield 'half cent rounds up once' => ['0.01', '0.005', [
            'soldFoodCost' => '0.01', 'grossFoodMargin' => '0.00', 'grossFoodMarginPercent' => '0.0000',
        ]];
        yield 'below half cent remains below rounding boundary' => ['0.01', '0.00499999999', [
            'soldFoodCost' => '0.00', 'grossFoodMargin' => '0.01', 'grossFoodMarginPercent' => '100.0000',
        ]];
        yield 'nonterminating margin percentage' => ['3.00', '1.00', [
            'soldFoodCost' => '1.00', 'grossFoodMargin' => '2.00', 'grossFoodMarginPercent' => '66.6667',
        ]];
    }

    #[DataProvider('invalidCommercialLines')]
    public function testCommercialLinesRequireValidStoredQuantitiesAndPrices(BillLineType $type, int $quantity, string $price): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BillLine(1, $type, 'Invalid sale', $quantity, $price);
    }

    public static function invalidCommercialLines(): iterable
    {
        yield [BillLineType::Dish, 0, '1.00'];
        yield [BillLineType::Dish, -1, '1.00'];
        yield [BillLineType::Dish, 2147483648, '1.00'];
        yield [BillLineType::Menu, 2, '150.00'];
        yield [BillLineType::Dish, 1, '-0.01'];
    }

    public function testRevenueAcceptsOnlyImmutableCommercialLineData(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BillMath::revenue([['price' => '150.00']]);
    }

    #[DataProvider('invalidFinancialInputs')]
    public function testFinancialInputsCannotContainNegativeRevenueOrSoldCost(string $revenue, string $cost): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BillMath::financialTotals($revenue, $cost);
    }

    public static function invalidFinancialInputs(): iterable
    {
        yield ['-0.01', '0'];
        yield ['1.00', '-0.01'];
    }
}
