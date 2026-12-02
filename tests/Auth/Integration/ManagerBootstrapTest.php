<?php

declare(strict_types=1);

namespace App\Tests\Auth\Integration;

use App\Auth\DTO\AccountDetailsInput;
use App\Auth\DTO\CreateManagerInput;
use App\Auth\Enum\UserRole;
use App\Auth\Exception\IdentityConflict;
use App\Auth\Service\IdentityLock;
use App\Auth\Service\ManagerBootstrapService;
use App\Tests\Auth\Support\ConcurrentOperations;
use App\Tests\Auth\Support\IdentityWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ManagerBootstrapTest extends IdentityWebTestCase
{
    use ConcurrentOperations;

    private function input(string $email = 'bootstrap@identity.test'): CreateManagerInput
    {
        return new CreateManagerInput($email, new AccountDetailsInput('Nadia', 'Bennani', 'LongManagerPassword123!', 'LongManagerPassword123!'));
    }

    public function testFirstManagerIsActiveNormalizedAndSecurelyHashed(): void
    {
        $user = self::getContainer()->get(ManagerBootstrapService::class)->create($this->input(' BOOTSTRAP@IDENTITY.TEST '));
        self::assertGreaterThan(0, $user->getId());
        self::assertSame('bootstrap@identity.test', $user->email);
        self::assertSame(UserRole::Manager, $user->role);
        self::assertTrue($user->isActive);
        self::assertNotSame('LongManagerPassword123!', $user->getPassword());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'LongManagerPassword123!'));
        self::assertSame(1, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user'));
    }

    public function testDuplicateEmailDoesNotOverwriteAnEmployee(): void
    {
        $existing = $this->staff(UserRole::Chef, 'bootstrap@identity.test');
        try {
            self::getContainer()->get(ManagerBootstrapService::class)->create($this->input());
            self::fail('An existing employee must never be promoted by bootstrap.');
        } catch (IdentityConflict) {
            self::assertSame('CHEF', $this->database()->fetchOne('SELECT role FROM app_user WHERE id = ?', [$existing->getId()]));
            self::assertSame(1, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user'));
        }
    }

    #[DataProvider('managerStates')]
    public function testAnyExistingManagerPreventsAnotherBootstrap(bool $active): void
    {
        $this->staff(active: $active);
        try {
            self::getContainer()->get(ManagerBootstrapService::class)->create($this->input());
            self::fail('Installation has already been initialized.');
        } catch (IdentityConflict) {
            self::assertSame(1, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user'));
        }
    }

    public static function managerStates(): iterable
    {
        yield 'active manager' => [true];
        yield 'inactive manager' => [false];
    }

    public function testConcurrentBootstrapCreatesExactlyOneManager(): void
    {
        $database = $this->database();
        $database->beginTransaction();
        self::getContainer()->get(IdentityLock::class)->managerLifecycle();
        self::assertSame(['CONFLICT', 'OK'], $this->race($database, [
            ['operation' => 'bootstrap', 'email' => 'first@identity.test'],
            ['operation' => 'bootstrap', 'email' => 'second@identity.test'],
        ]));
        self::assertSame(1, (int) $database->fetchOne("SELECT count(*) FROM app_user WHERE role = 'MANAGER' AND is_active"));
    }
}
