<?php

declare(strict_types=1);

namespace App\Auth\Exception;

final class InvitationDeliveryFailed extends \DomainException
{
    public function __construct(public readonly int $invitationId)
    {
        parent::__construct('Invitation enregistrée, mais envoi impossible. Renvoyez ou révoquez l’invitation.');
    }
}
