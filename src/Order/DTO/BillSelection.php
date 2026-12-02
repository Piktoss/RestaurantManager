<?php

declare(strict_types=1);

namespace App\Order\DTO;

final readonly class BillSelection
{
    public function __construct(public string $dishName, public int $quantity = 1)
    {
    }
}
