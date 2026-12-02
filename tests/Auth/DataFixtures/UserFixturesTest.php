<?php

declare(strict_types=1);

namespace App\Tests\Auth\DataFixtures;

use App\Auth\DataFixtures\UserFixtures;
use App\Auth\Entity\User;
use App\Tests\Shared\DataFixtures\FixtureDatabaseTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserFixturesTest extends FixtureDatabaseTestCase
{
    public function testAllDemoPasswordsAndRoles(): void
    {
        $entityManager = self::getContainer()->get('doctrine')->getManager();
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertSame(3, (int) $this->database->fetchOne('SELECT count(*) FROM app_user'));
        foreach (UserFixtures::ACCOUNTS as [, , $email, $password, $role]) {
            $user = $entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
            self::assertInstanceOf(User::class, $user);
            self::assertTrue($user->isActive);
            self::assertSame($role, $user->role);
            self::assertNotSame($password, $user->passwordHash);
            self::assertTrue($hasher->isPasswordValid(UserFixtures::passwordUser($user), $password));
            self::assertFalse($hasher->isPasswordValid(UserFixtures::passwordUser($user), 'invalid-demo-password'));
        }

        self::assertSame(0, (int) $this->database->fetchOne('SELECT count(*) FROM user_invitation'));
    }
}
