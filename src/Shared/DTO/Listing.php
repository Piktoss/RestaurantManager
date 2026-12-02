<?php

declare(strict_types=1);

namespace App\Shared\DTO;

final readonly class Listing
{
    public int $pages;

    public function __construct(public array $rows, public int $total, public int $page, public int $perPage = 24)
    {
        $this->pages = max(1, (int) ceil($total / $perPage));
    }
}
