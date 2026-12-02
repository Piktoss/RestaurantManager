<?php

declare(strict_types=1);

namespace App\Purchasing\Service;

use App\Shared\Service\Decimal;

final class PurchaseMath
{
    public static function baseQuantity(string $quantity, string $packageQuantity): string
    {
        return Decimal::quantity(Decimal::mul(Decimal::quantity($quantity), Decimal::quantity($packageQuantity)));
    }

    public static function lineValue(string $quantity, string $unitPrice): string
    {
        return Decimal::mul(Decimal::quantity($quantity), Decimal::money($unitPrice));
    }
}
