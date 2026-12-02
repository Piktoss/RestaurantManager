<?php

declare(strict_types=1);

namespace App\Auth\Repository;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Auth\Service\EmailAddress;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/** @extends ServiceEntityRepository<User> */
class UserRepository extends ServiceEntityRepository implements UserLoaderInterface, PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function loadUserByIdentifier(string $identifier): ?User
    {
        return $this->findOneBy(['email' => EmailAddress::normalize($identifier)]);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException();
        }

        $user->passwordHash = $newHashedPassword;
        $this->getEntityManager()->flush();
    }

    public function findLocked(int $id, LockMode $mode = LockMode::PESSIMISTIC_WRITE): ?User
    {
        $user = $this->find($id);
        if ($user !== null) {
            $this->getEntityManager()->refresh($user, $mode);
        }

        return $user;
    }

    public function countActiveManagers(): int
    {
        return $this->count(['role' => UserRole::Manager, 'isActive' => true]);
    }
}
