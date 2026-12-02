<?php

declare(strict_types=1);

namespace App\Tests\Auth\Integration;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Auth\Repository\UserRepository;
use App\Tests\Auth\Support\IdentityWebTestCase;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AccountPersistenceTest extends IdentityWebTestCase
{
    public function testPasswordsVerifyThroughTheConfiguredSymfonyHasher(): void
    {
        $user = $this->staff();
        $this->entityManager()->clear();
        $persisted = self::getContainer()->get(UserRepository::class)->loadUserByIdentifier(' MANAGER@IDENTITY.TEST ');
        self::assertSame($user->getId(), $persisted->getId());
        self::assertNotSame('IdentityPassword123!', $persisted->getPassword());
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($persisted, 'IdentityPassword123!'));
        self::assertFalse($hasher->isPasswordValid($persisted, 'wrong'));
    }

    public function testNormalizedEmailUniquenessAcrossIndependentConnections(): void
    {
        $user = $this->staff(email: ' Staff@Identity.Test ');
        self::assertSame('staff@identity.test', $user->email);
        $second = DriverManager::getConnection($this->database()->getParams());
        try {
            $duplicate = new User('A', 'B', ' STAFF@IDENTITY.TEST ', 'hash', UserRole::Waiter);
            $this->expectException(UniqueConstraintViolationException::class);
            $second->insert('app_user', [
                'first_name' => $duplicate->firstName, 'last_name' => $duplicate->lastName,
                'email' => $duplicate->email, 'password' => $duplicate->passwordHash,
                'role' => $duplicate->role->value, 'is_active' => 'true', 'created_at' => '2026-12-02T00:00:00Z',
            ]);
        } finally {
            $second->close();
        }
    }
}
