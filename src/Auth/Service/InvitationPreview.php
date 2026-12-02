<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Auth\Exception\InvalidInvitation;
use App\Auth\Repository\UserInvitationRepository;
use Psr\Clock\ClockInterface;

/** Safe read projection, never accepts or consumes an invitation. */
final readonly class InvitationPreview
{
    public function __construct(private UserInvitationRepository $invitations, private ClockInterface $clock)
    {
    }

    public function read(#[\SensitiveParameter] string $token): array
    {
        if (!InvitationToken::isWellFormed($token)) {
            throw new InvalidInvitation();
        }
        $invitation = $this->invitations->findOneBy(['tokenHash' => InvitationToken::digest($token)]);
        if ($invitation === null || !$invitation->isUsableAt($this->clock->now())) {
            throw new InvalidInvitation();
        }

        return ['email' => $invitation->email, 'role' => $invitation->role->value];
    }
}
