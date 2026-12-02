<?php

declare(strict_types=1);

namespace App\Stock\DTO;

final readonly class ProductionPreview
{
    /** @param array<int, string> $requirements @param array<int, string> $availableQuantities */
    public function __construct(
        public int $ingredientId,
        public string $plannedQuantity,
        public array $requirements,
        public array $availableQuantities,
        public bool $canProduce,
    ) {
    }
}
