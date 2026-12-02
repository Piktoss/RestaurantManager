<?php

declare(strict_types=1);

namespace App\Order\DTO;

use App\Order\Enum\BillLineType;
use App\Shared\Service\Decimal;

final readonly class BillLine
{
    public string $unitPrice;
    public string $lineTotal;

    /** @param list<BillSelection> $selections */
    public function __construct(public int $sourceId, public BillLineType $type, public string $name, public int $quantity, string $unitPrice, public array $selections = [])
    {
        if ($quantity < 1 || $quantity > 2147483647 || ($type === BillLineType::Menu && $quantity !== 1)) {
            throw new \InvalidArgumentException('Bill quantities must reflect the persisted commercial sale.');
        }
        foreach ($selections as $selection) {
            if (!$selection instanceof BillSelection) {
                throw new \InvalidArgumentException('Bill selections must be immutable snapshots.');
            }
        }
        $this->unitPrice = Decimal::money($unitPrice);
        // A computed total has no numeric(20,2) storage column. Preserve its full
        // precision even if quantity × stored unit price exceeds that field.
        $this->lineTotal = Decimal::round(Decimal::mul($this->unitPrice, (string) $quantity), 2);
    }
}
