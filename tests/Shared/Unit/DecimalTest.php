<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit;

use App\Shared\Service\Decimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecimalTest extends TestCase
{
    public function testArithmeticKeepsExactFractionsAndDoesNotUseGlobalBcScale(): void
    {
        $previous = bcscale(1);
        try {
            self::assertSame('0.3', Decimal::add('0.1', '0.2'));
            self::assertSame('-0.1', Decimal::sub('0.2', '0.3'));
            self::assertSame('0.00000000000000000000000000000000000002', Decimal::mul('0.0000000000000000001', '0.0000000000000000002'));
            self::assertSame('99999999999999999.999', Decimal::add('99999999999999999', '0.999'));
            self::assertSame('-6.25', Decimal::mul('-2.5', '2.5'));
            self::assertSame('0', Decimal::sub('1.00', '1'));
            self::assertSame('1.25', Decimal::div('5', '4'));
            self::assertSame('0.' . str_repeat('3', 48), Decimal::div('1', '3'));
            self::assertSame('-0.33333', Decimal::div('-1', '3', 5));
            self::assertSame(1, bcscale());
        } finally {
            bcscale($previous);
        }
    }

    public function testComparisonsDoNotRoundAwaySmallDifferences(): void
    {
        self::assertSame(1, Decimal::compare('0.00000000000000000000000000000000000000000000000001', '0'));
        self::assertSame(-1, Decimal::compare('-0.00000000000000000000000000000000000000000000000001', '0'));
        self::assertSame(0, Decimal::compare('0001.2300', '1.23'));
        self::assertSame(0, Decimal::compare('-0.00', '0'));
    }

    #[DataProvider('normalizedValues')]
    public function testValidationNormalizesOnlyDecimalSpelling(string $input, string $expected): void
    {
        self::assertSame($expected, Decimal::validate($input));
    }

    public static function normalizedValues(): iterable
    {
        yield ['000123.45000', '123.45'];
        yield ['-000123.45000', '-123.45'];
        yield ['-000.000', '0'];
        yield ['000', '0'];
        yield ['0.000001', '0.000001'];
    }

    #[DataProvider('malformedValues')]
    public function testMalformedAndUnboundedValuesAreRejected(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Decimal::validate($input);
    }

    public static function malformedValues(): iterable
    {
        foreach (['', ' ', ' 1', '1 ', "1\n", '+1', '.1', '1.', '1e3', '1E-3', 'NaN', 'INF', '1,2', '--1', '1.2.3', '0x10', '١', str_repeat('1', 257)] as $value) {
            yield [$value];
        }
    }

    #[DataProvider('roundingValues')]
    public function testRoundingUsesHalfAwayFromZero(string $input, int $scale, string $expected): void
    {
        self::assertSame($expected, Decimal::round($input, $scale));
    }

    public static function roundingValues(): iterable
    {
        yield ['1.2349', 2, '1.23'];
        yield ['1.235', 2, '1.24'];
        yield ['-1.2349', 2, '-1.23'];
        yield ['-1.235', 2, '-1.24'];
        yield ['-0.0049', 2, '0.00'];
        yield ['-0.005', 2, '-0.01'];
        yield ['0.005', 2, '0.01'];
        yield ['99.9995', 3, '100.000'];
        yield ['1.5', 0, '2'];
        yield ['-1.5', 0, '-2'];
        yield ['-0.0', 0, '0'];
        yield ['12', 3, '12.000'];
    }

    public function testStorageHelpersMatchExistingPostgreSqlPrecision(): void
    {
        self::assertSame('99999999999999999.999', Decimal::quantity('99999999999999999.999'));
        self::assertSame('999999999999.99999999', Decimal::cost('999999999999.99999999'));
        self::assertSame('999999999999999999.99', Decimal::money('999999999999999999.99'));
        self::assertSame('0.001', Decimal::quantity('0.0005'));
        self::assertSame('0.000', Decimal::quantity('0', false));
        self::assertSame('0.000', Decimal::quantity('0.0004', false));
        self::assertSame('0.00000000', Decimal::cost('0'));
        self::assertSame('0.00', Decimal::money('0.004'));
        self::assertSame('0', Decimal::nonNegative('-0.00'));
        self::assertSame('0.1235', Decimal::storage('0.12345', 4, 4));
        self::assertSame('-1.235', Decimal::storage('-1.2345', 20, 3));
    }

    #[DataProvider('overflowingValues')]
    public function testStorageRejectsOverflowIncludingRoundingCarry(string $input, int $precision, int $scale): void
    {
        $this->expectException(\OverflowException::class);
        Decimal::storage($input, $precision, $scale);
    }

    public static function overflowingValues(): iterable
    {
        yield ['100000000000000000', 20, 3];
        yield ['99999999999999999.9995', 20, 3];
        yield ['-99999999999999999.9995', 20, 3];
        yield ['999999999999.999999995', 20, 8];
        yield ['999999999999999999.995', 20, 2];
        yield ['0.99995', 4, 4];
    }

    #[DataProvider('invalidPositiveQuantities')]
    public function testPositiveQuantitiesCannotDisappearOrBecomeNegative(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Decimal::quantity($value);
    }

    public static function invalidPositiveQuantities(): iterable
    {
        yield ['0'];
        yield ['-0'];
        yield ['-1'];
        yield ['-0.0001'];
        yield ['0.000499999'];
    }

    #[DataProvider('nonnegativeHelpers')]
    public function testNonnegativeHelpersRejectNegativesBeforeRounding(string $method): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Decimal::$method('-0.000000000001');
    }

    public static function nonnegativeHelpers(): iterable
    {
        yield ['nonNegative'];
        yield ['money'];
        yield ['cost'];
    }

    public function testNonnegativeCountStillRejectsNegativeQuantity(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Decimal::quantity('-0.0001', false);
    }

    public function testExactMoneyAndWeightedAverageDoNotRoundIntermediateProducts(): void
    {
        self::assertSame('0.30', Decimal::money(Decimal::add('0.1', '0.2')));
        $value = Decimal::add(Decimal::mul('3', '0.33333333'), Decimal::mul('2', '0.12345678'));
        self::assertSame('1.24691355', $value);
        self::assertSame('0.24938271', Decimal::cost(Decimal::div($value, '5')));
        self::assertSame('100.00', Decimal::money(Decimal::div('40', Decimal::sub('1', Decimal::div('60', '100')))));
        self::assertSame('0.01', Decimal::money(Decimal::add(Decimal::mul('0.1', '0.025'), Decimal::mul('0.1', '0.025'))));
    }

    #[DataProvider('invalidStorageParameters')]
    public function testInvalidStorageParametersAreRejected(int $precision, int $scale): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Decimal::storage('1', $precision, $scale);
    }

    public static function invalidStorageParameters(): iterable
    {
        yield [0, 0];
        yield [2, 3];
        yield [20, -1];
        yield [257, 2];
    }

    #[DataProvider('invalidScales')]
    public function testInvalidDivisionAndRoundingScalesAreRejected(string $operation, int $scale): void
    {
        $this->expectException(\InvalidArgumentException::class);
        if ($operation === 'div') {
            Decimal::div('1', '2', $scale);
        } else {
            Decimal::round('1', $scale);
        }
    }

    public static function invalidScales(): iterable
    {
        yield ['div', -1];
        yield ['div', 257];
        yield ['round', -1];
        yield ['round', 257];
    }

    public function testDivisionRejectsAllSpellingsOfZero(): void
    {
        $this->expectException(\DivisionByZeroError::class);
        Decimal::div('1', '-000.000');
    }

    public function testFloatsCannotEnterTheDecimalBoundary(): void
    {
        $this->expectException(\TypeError::class);
        Decimal::money(0.1);
    }
}
