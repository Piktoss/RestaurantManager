<?php

declare(strict_types=1);

namespace App\Order\Service;

use App\Order\DTO\BillLine;
use App\Shared\Service\Decimal;

final class BillMath
{
    /** Only commercial billable lines enter this calculation; menu children are selections. */
    public static function revenue(array $lines): string
    {
        $total = '0';
        foreach ($lines as $line) {
            if (!$line instanceof BillLine) {
                throw new \InvalidArgumentException('Immutable commercial bill lines are required.');
            }
            $total = Decimal::add($total, $line->lineTotal);
        }

        return Decimal::round($total, 2);
    }

    /** @return array{soldFoodCost: string, grossFoodMargin: string, grossFoodMarginPercent: ?string} */
    public static function financialTotals(string $revenue, string $exactFoodCost): array
    {
        $revenue = Decimal::round(Decimal::nonNegative($revenue), 2);
        $cost = Decimal::round(Decimal::nonNegative($exactFoodCost), 2);
        $margin = Decimal::round(Decimal::sub($revenue, $cost), 2);
        $percentage = Decimal::compare($revenue, '0') > 0
            ? Decimal::round(Decimal::mul(Decimal::div($margin, $revenue), '100'), 4) : null;

        return ['soldFoodCost' => $cost, 'grossFoodMargin' => $margin, 'grossFoodMarginPercent' => $percentage];
    }
}
