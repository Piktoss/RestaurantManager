<?php

declare(strict_types=1);

namespace App\Tests\Order\Unit;

use App\Order\Service\MenuPriceAllocator;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\Decimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MenuPriceAllocatorTest extends TestCase
{
    #[DataProvider('allocations')]
    public function testMenuAllocationPreservesEveryCentWithDeterministicRemainders(string $price, array $weights, array $expected): void
    {
        $allocated = MenuPriceAllocator::allocate($price, $weights);
        self::assertSame($expected, $allocated);
        $sum = '0';
        foreach ($allocated as $value) {
            $sum = Decimal::add($sum, $value);
        }
        self::assertSame(Decimal::money($price), Decimal::money($sum));
    }

    public static function allocations(): iterable
    {
        yield 'proportional standalone values' => [
            '150.00', ['STARTER' => '65.00', 'MAIN_COURSE' => '150.00', 'DESSERT' => '85.00'],
            ['STARTER' => '32.50', 'MAIN_COURSE' => '75.00', 'DESSERT' => '42.50'],
        ];
        yield 'equal positive weights' => [
            '100.00', ['STARTER' => '1.00', 'MAIN_COURSE' => '1.00', 'DESSERT' => '1.00'],
            ['STARTER' => '33.34', 'MAIN_COURSE' => '33.33', 'DESSERT' => '33.33'],
        ];
        yield 'largest fractional remainder receives cent' => [
            '1.00', ['STARTER' => '1.00', 'MAIN_COURSE' => '2.00', 'DESSERT' => '3.00'],
            ['STARTER' => '0.17', 'MAIN_COURSE' => '0.33', 'DESSERT' => '0.50'],
        ];
        yield 'two equal residual cents' => [
            '0.05', ['STARTER' => '1.00', 'MAIN_COURSE' => '1.00', 'DESSERT' => '1.00'],
            ['STARTER' => '0.02', 'MAIN_COURSE' => '0.02', 'DESSERT' => '0.01'],
        ];
        yield 'all zero standalone values use equal allocation' => [
            '10.00', ['STARTER' => '0.00', 'MAIN_COURSE' => '0.00', 'DESSERT' => '0.00'],
            ['STARTER' => '3.34', 'MAIN_COURSE' => '3.33', 'DESSERT' => '3.33'],
        ];
        yield 'zero priced menu' => [
            '0.00', ['STARTER' => '65.00', 'MAIN_COURSE' => '150.00', 'DESSERT' => '85.00'],
            ['STARTER' => '0.00', 'MAIN_COURSE' => '0.00', 'DESSERT' => '0.00'],
        ];
        yield 'zero weight children receive zero' => [
            '150.00', ['STARTER' => '0.00', 'MAIN_COURSE' => '1.00', 'DESSERT' => '0.00'],
            ['STARTER' => '0.00', 'MAIN_COURSE' => '150.00', 'DESSERT' => '0.00'],
        ];
        yield 'ties follow explicit input order' => [
            '0.01', ['DESSERT' => '1.00', 'STARTER' => '1.00', 'MAIN_COURSE' => '1.00'],
            ['DESSERT' => '0.01', 'STARTER' => '0.00', 'MAIN_COURSE' => '0.00'],
        ];
        yield 'schema maximum never passes through machine integer or float' => [
            '999999999999999999.99', ['STARTER' => '0.00', 'MAIN_COURSE' => '0.00', 'DESSERT' => '0.00'],
            ['STARTER' => '333333333333333333.33', 'MAIN_COURSE' => '333333333333333333.33', 'DESSERT' => '333333333333333333.33'],
        ];
    }

    public function testAnAllocationNeedsAtLeastOneChild(): void
    {
        $this->expectException(BusinessRuleViolation::class);
        MenuPriceAllocator::allocate('10.00', []);
    }

    #[DataProvider('negativeValues')]
    public function testNegativePricesAndStandaloneWeightsAreRejected(string $price, array $weights): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MenuPriceAllocator::allocate($price, $weights);
    }

    public static function negativeValues(): iterable
    {
        yield ['-0.01', ['STARTER' => '1.00', 'MAIN_COURSE' => '1.00', 'DESSERT' => '1.00']];
        yield ['10.00', ['STARTER' => '-0.01', 'MAIN_COURSE' => '1.00', 'DESSERT' => '1.00']];
    }
}
