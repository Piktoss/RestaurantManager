<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit;

use App\Shared\Enum\Unit;
use App\Shared\Service\UnitConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnitConverterTest extends TestCase
{
    #[DataProvider('conversions')]
    public function testConversionsAreExactInBothDirections(string $value, Unit|string $from, Unit|string $to, string $expected): void
    {
        self::assertSame($expected, (new UnitConverter())->convert($value, $from, $to));
    }

    public static function conversions(): iterable
    {
        yield ['1.2345', 'kg', Unit::Gram, '1234.5'];
        yield ['1234.5', Unit::Gram, 'kg', '1.2345'];
        yield ['0.000001', 'kg', 'g', '0.001'];
        yield ['0.001', 'g', 'kg', '0.000001'];
        yield ['1.25', 'l', Unit::Millilitre, '1250'];
        yield ['1250', Unit::Millilitre, 'l', '1.25'];
        yield ['0.001', Unit::Piece, 'piece', '0.001'];
        yield ['0', 'g', 'kg', '0'];
        yield ['-2', 'kg', 'g', '-2000'];
        yield ['0.' . str_repeat('0', 60) . '1', 'g', 'kg', '0.' . str_repeat('0', 63) . '1'];
    }

    public function testCanonicalQuantitiesUseSchemaScaleAndFractionalPiecePolicy(): void
    {
        $converter = new UnitConverter();
        self::assertSame('1234.568', $converter->toCanonical('1.2345678', 'kg', Unit::Gram));
        self::assertSame('1250.000', $converter->toCanonical('1.25', 'l', Unit::Millilitre));
        self::assertSame('0.001', $converter->toCanonical('0.001', Unit::Piece, Unit::Piece));
        self::assertSame('0.000', $converter->toCanonical('0', Unit::Piece, Unit::Piece, false));
        self::assertSame('99999999999999999.999', $converter->toCanonical('99999999999999.999999', 'kg', Unit::Gram));
    }

    #[DataProvider('incompatibleUnits')]
    public function testUnsupportedAndIncompatibleUnitsAreRejected(Unit|string $from, Unit|string $to): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new UnitConverter())->convert('1', $from, $to);
    }

    public static function incompatibleUnits(): iterable
    {
        yield [Unit::Gram, Unit::Millilitre];
        yield ['kg', 'l'];
        yield [Unit::Piece, Unit::Gram];
        yield ['ml', 'piece'];
        yield ['oz', 'g'];
        yield ['g', ''];
        yield [' g', 'g'];
    }

    #[DataProvider('invalidQuantities')]
    public function testCanonicalQuantityValidationCannotBeBypassed(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new UnitConverter())->toCanonical($value, 'kg', Unit::Gram);
    }

    public static function invalidQuantities(): iterable
    {
        yield ['-1'];
        yield ['0'];
        yield ['0.0000001'];
        yield ['1e3'];
        yield ['2,5'];
    }

    public function testCanonicalConversionRejectsOverflowAfterConversion(): void
    {
        $this->expectException(\OverflowException::class);
        (new UnitConverter())->toCanonical('100000000000000', 'kg', Unit::Gram);
    }
}
