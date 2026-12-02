<?php

declare(strict_types=1);

namespace App\Stock\DTO;

use DateTimeImmutable;

/** Operational result; financial batch data is not exposed to a chef. */
final readonly class ProductionReceipt
{
    public function __construct(
        public int $batchId,
        public int $ingredientId,
        public string $plannedQuantity,
        public string $producedQuantity,
        public DateTimeImmutable $createdAt,
    ) {
    }
}
