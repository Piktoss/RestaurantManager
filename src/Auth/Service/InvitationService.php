<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Auth\DTO\AccountDetailsInput;
use App\Auth\DTO\InviteEmployeeInput;
use App\Auth\Entity\User;
use App\Auth\Entity\UserInvitation;
use App\Auth\Enum\UserRole;
use App\Auth\Exception\IdentityConflict;
use App\Auth\Exception\InvalidIdentityInput;
use App\Auth\Exception\InvalidInvitation;
use App\Auth\Repository\UserInvitationRepository;
use App\Auth\Repository\UserRepository;
use App\Auth\Security\EmployeeManagementPolicy;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class InvitationService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserRepository $users,
        private UserInvitationRepository $invitations,
        private IdentityLock $locks,
        private EmployeeManagementPolicy $policy,
        private IdentityInputValidator $validator,
        private InvitationToken $tokens,
        private ClockInterface $clock,
        private UserPasswordHasherInterface $passwordHasher,
        private InvitationMailer $mailer,
    ) {
    }

    public function invite(User $actor, InviteEmployeeInput $input): UserInvitation
    {
        $this->policy->denyUnlessAllowed($actor);
        $this->validator->validate($input);
        if ($this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Invitation delivery requires ownership of the outer transaction.');
        }
        $token = $this->tokens->generate();
        $invitation = $this->entityManager->wrapInTransaction(function () use ($actor, $input, $token): UserInvitation {
            $this->locks->email($input->email);
            $manager = $actor->getId() === null ? null : $this->users->findLocked($actor->getId(), LockMode::PESSIMISTIC_READ);
            $this->policy->denyUnlessAllowed($manager);
            if ($this->users->loadUserByIdentifier($input->email) !== null) {
                throw new IdentityConflict('Un compte utilise déjà cette adresse e-mail.');
            }
            $now = $this->now();
            foreach ($this->invitations->pendingForEmail($input->email) as $pending) {
                $pending->revokedAt = $now;
            }
            $invitation = new UserInvitation(
                $input->email,
                UserRole::from(substr($input->role, 5)),
                InvitationToken::digest($token),
                $manager,
                $now->modify('+48 hours'),
                createdAt: $now,
            );
            $this->entityManager->persist($invitation);

            return $invitation;
        });
        // wrapInTransaction has committed and released locks before any transport call.
        $this->mailer->deliver($invitation, $token);

        return $invitation;
    }

    public function accept(#[\SensitiveParameter] string $token, #[\SensitiveParameter] AccountDetailsInput $input): void
    {
        if (!InvitationToken::isWellFormed($token)) {
            throw new InvalidInvitation();
        }
        $this->validator->validate($input);
        $candidate = $this->invitations->findOneBy(['tokenHash' => InvitationToken::digest($token)]);
        if ($candidate === null) {
            throw new InvalidInvitation();
        }

        try {
            $this->entityManager->wrapInTransaction(function () use ($candidate, $input): void {
                $this->locks->email($candidate->email);
                $invitation = $this->invitations->findLocked($candidate->getId());
                $now = $this->now();
                if (
                    $invitation === null || !$invitation->isUsableAt($now)
                    || $this->users->loadUserByIdentifier($invitation->email) !== null
                ) {
                    throw new InvalidInvitation();
                }
                try {
                    $this->validator->validate(new InviteEmployeeInput($invitation->email, 'ROLE_' . $invitation->role->value));
                } catch (InvalidIdentityInput) {
                    throw new InvalidInvitation();
                }
                $user = new User($input->firstName, $input->lastName, $invitation->email, '', $invitation->role, createdAt: $now);
                $user->passwordHash = $this->passwordHasher->hashPassword($user, $input->password);
                $this->entityManager->persist($user);
                $invitation->acceptedAt = $now;
                $invitation->acceptedBy = $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw new InvalidInvitation();
        }
    }

    public function revoke(User $actor, int $invitationId): void
    {
        $this->policy->denyUnlessAllowed($actor);
        $candidate = $this->invitations->find($invitationId) ?? throw new InvalidInvitation();
        $this->entityManager->wrapInTransaction(function () use ($actor, $candidate): void {
            $this->locks->email($candidate->email);
            $manager = $actor->getId() === null ? null : $this->users->findLocked($actor->getId(), LockMode::PESSIMISTIC_READ);
            $this->policy->denyUnlessAllowed($manager);
            $invitation = $this->invitations->findLocked($candidate->getId()) ?? throw new InvalidInvitation();
            if ($invitation->acceptedAt !== null) {
                throw new IdentityConflict('Une invitation acceptée ne peut pas être révoquée.');
            }
            $invitation->revokedAt ??= $this->now();
        });
    }

    private function now(): DateTimeImmutable
    {
        // The existing PostgreSQL columns have whole-second precision.
        return (new DateTimeImmutable('@' . $this->clock->now()->getTimestamp()))->setTimezone(new DateTimeZone('UTC'));
    }
}
