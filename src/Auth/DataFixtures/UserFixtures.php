<?php

declare(strict_types=1);

namespace App\Auth\DataFixtures;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

final class UserFixtures extends Fixture
{
    /** Public local demonstration credentials; never use these accounts in production. */
    public const ACCOUNTS = [
        'manager' => ['Nadia', 'Bennani', 'manager@restaurant.test', 'Manager123!', UserRole::Manager],
        'chef' => ['Youssef', 'Amrani', 'chef@restaurant.test', 'Chef123!', UserRole::Chef],
        'waiter' => ['Salma', 'Idrissi', 'waiter@restaurant.test', 'Waiter123!', UserRole::Waiter],
    ];

    public function __construct(private readonly UserPasswordHasherInterface $passwordHasher)
    {
    }

    public function load(ObjectManager $manager): void
    {
        foreach (self::ACCOUNTS as $key => [$firstName, $lastName, $email, $password, $role]) {
            $user = new User(
                $firstName,
                $lastName,
                $email,
                '',
                $role,
                createdAt: new DateTimeImmutable('2026-11-29T12:00:00+00:00'),
            );
            $user->passwordHash = $this->passwordHasher->hashPassword(self::passwordUser($user), $password);
            $manager->persist($user);
            $this->addReference('user.'.$key, $user);
        }

        $manager->flush();
    }

    /** Approved fixture-only adapter: the persistence model is not a security user yet. */
    public static function passwordUser(User $user): PasswordAuthenticatedUserInterface
    {
        return new class ($user) implements PasswordAuthenticatedUserInterface {
            public function __construct(private readonly User $user)
            {
            }

            public function getPassword(): ?string
            {
                return $this->user->passwordHash;
            }
        };
    }
}
