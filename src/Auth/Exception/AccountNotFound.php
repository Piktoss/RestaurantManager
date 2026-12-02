<?php

declare(strict_types=1);

namespace App\Auth\Exception;

final class AccountNotFound extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Compte introuvable.');
    }
}
