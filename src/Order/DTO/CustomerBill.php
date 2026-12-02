<?php

declare(strict_types=1);

namespace App\Order\DTO;

use DateTimeImmutable;

final readonly class CustomerBill
{
    /** @param list<BillLine> $items */
    public function __construct(public int $orderId, public string $reference, public int $tableNumber, public DateTimeImmutable $createdAt, public DateTimeImmutable $closedAt, public array $items, public string $revenue)
    {
    }
}
