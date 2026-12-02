<?php

declare(strict_types=1);

namespace App\Tests\Stock\Unit;

use App\Shared\Exception\BusinessRuleViolation;
use App\Stock\Service\StockMath;
use PHPUnit\Framework\TestCase;

final class ValuationPrecisionTest extends TestCase
{
    public function testPositiveCarryingValueCannotSilentlyBecomeFreeAfterDilution(): void
    {
        $this->expectException(BusinessRuleViolation::class);
        StockMath::weightedAverage('1', '0.00000001', '1000', '0');
    }

    public function testGenuinelyFreeIncomingStockRemainsRepresentable(): void
    {
        self::assertSame('0.00000000', StockMath::weightedAverage('0', '0', '1000000000', '0'));
    }
}
