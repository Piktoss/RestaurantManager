<?php

declare(strict_types=1);

namespace App\Order\DTO;

/** Manager-only gross food results. This is not net restaurant profit. */
final readonly class FinancialBill
{
    public function __construct(public CustomerBill $bill, public string $soldFoodCost, public string $grossFoodMargin, public ?string $grossFoodMarginPercent, public string $exactSoldFoodCost)
    {
    }
}
