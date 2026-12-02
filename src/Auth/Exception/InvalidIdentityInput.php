<?php

declare(strict_types=1);

namespace App\Auth\Exception;

final class InvalidIdentityInput extends \DomainException
{
    /** @param array<string, string> $errors Safe field names/messages; never submitted values. */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Données invalides.');
    }
}
