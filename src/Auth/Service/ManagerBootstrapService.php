<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Auth\DTO\CreateManagerInput;
use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Auth\Exception\IdentityConflict;
use App\Auth\Repository\UserRepository;
use DateTimeZone;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class ManagerBootstrapService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserRepository $users,
        private IdentityLock $locks,
        private IdentityInputValidator $validator,
        private UserPasswordHasherInterface $passwordHasher,
        private ClockInterface $clock,
    ) {
    }

    public function create(#[\SensitiveParameter] CreateManagerInput $input): User
    {
        $this->validator->validate($input);
        try {
            return $this->entityManager->wrapInTransaction(function () use ($input): User {
                $this->locks->managerLifecycle();
                $this->locks->email($input->email);
                if ($this->users->loadUserByIdentifier($input->email) !== null) {
                    throw new IdentityConflict('Un compte utilise déjà cette adresse e-mail.');
                }
                // An inactive manager also means the installation has already been bootstrapped.
                if ($this->users->count(['role' => UserRole::Manager]) > 0) {
                    throw new IdentityConflict('L’installation possède déjà un responsable.');
                }
                $user = new User(
                    $input->account->firstName, $input->account->lastName, $input->email, '', UserRole::Manager,
                    createdAt: $this->clock->now()->setTimezone(new DateTimeZone('UTC')),
                );
                $user->passwordHash = $this->passwordHasher->hashPassword($user, $input->account->password);
                $this->entityManager->persist($user);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw new IdentityConflict('Un compte utilise déjà cette adresse e-mail.');
        }
    }
}
