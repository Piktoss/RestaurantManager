<?php

declare(strict_types=1);

namespace App\Tests\Purchasing\Unit;

use App\Purchasing\Service\PurchaseMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PurchaseMathTest extends TestCase
{
    #[DataProvider('baseQuantities')]
    public function testPurchasedPackagesConvertToCanonicalBaseQuantity(string $quantity, string $packageQuantity, string $expected): void
    {
        self::assertSame($expected, PurchaseMath::baseQuantity($quantity, $packageQuantity));
    }

    public static function baseQuantities(): iterable
    {
        yield ['2', '1000', '2000.000'];
        yield ['0.5', '250', '125.000'];
        yield ['1.001', '0.001', '0.001'];
        yield ['1', '99999999999999999.999', '99999999999999999.999'];
    }

    public function testLineValueRetainsSubCentPrecisionUntilPurchaseTotalRounding(): void
    {
        self::assertSame('15.22756', PurchaseMath::lineValue('1.234', '12.34'));
        self::assertSame('0.005', PurchaseMath::lineValue('0.5', '0.01'));
        self::assertSame('0', PurchaseMath::lineValue('1', '0'));
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidPurchaseQuantitiesPackagesAndPricesAreRejected(string $operation, string $quantity, string $other): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PurchaseMath::$operation($quantity, $other);
    }

    public static function invalidInputs(): iterable
    {
        yield ['baseQuantity', '0', '1'];
        yield ['baseQuantity', '-1', '1'];
        yield ['baseQuantity', '1', '0'];
        yield ['baseQuantity', '1', '-1'];
        yield ['baseQuantity', '0.001', '0.001'];
        yield ['lineValue', '0', '1'];
        yield ['lineValue', '1', '-0.01'];
        yield ['lineValue', '1e3', '1'];
    }

    public function testOverflowingReceivedQuantityIsRejectedBeforePersistence(): void
    {
        $this->expectException(\OverflowException::class);
        PurchaseMath::baseQuantity('2', '99999999999999999.999');
    }
}
