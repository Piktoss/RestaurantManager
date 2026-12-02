<?php

declare(strict_types=1);

namespace App\Shared\Http;

final readonly class ActionResult
{
    public function __construct(public bool $succeeded = false, public mixed $value = null, public int $status = 200)
    {
    }
}
