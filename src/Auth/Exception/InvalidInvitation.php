<?php

declare(strict_types=1);

namespace App\Auth\Exception;

final class InvalidInvitation extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Invitation invalide ou indisponible.');
    }
}
