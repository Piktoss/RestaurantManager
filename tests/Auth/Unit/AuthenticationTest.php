<?php

declare(strict_types=1);

namespace App\Tests\Auth\Unit;

use App\Auth\DTO\LoginInput;
use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Auth\Security\LoginSuccessListener;
use App\Auth\Security\UserChecker;
use App\Auth\Service\EmailAddress;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Validator\Validation;

final class AuthenticationTest extends TestCase
{
    public function testEveryStoredRoleMapsToExactlyOneSecurityRole(): void
    {
        foreach (UserRole::cases() as $role) {
            $user = new User('A', 'B', ' Employee@Restaurant.test ', 'hash', $role);
            self::assertSame(['ROLE_' . $role->value], $user->getRoles());
            self::assertSame('employee@restaurant.test', $user->getUserIdentifier());
            self::assertSame('employee@restaurant.test', EmailAddress::normalize(' Employee@Restaurant.test '));
            self::assertSame('hash', $user->getPassword());
        }
    }

    public function testAccountRefreshDetectsSecurityChangesAndSessionExcludesPasswordHash(): void
    {
        $user = new User('A', 'B', 'a@b.test', 'sensitive-hash', UserRole::Chef);
        $sessionUser = unserialize(serialize($user));
        self::assertStringNotContainsString('sensitive-hash', serialize($user));
        self::assertTrue($sessionUser->isEqualTo($user));
        $user->lastLoginAt = new \DateTimeImmutable();
        self::assertTrue($sessionUser->isEqualTo($user));
        foreach (['isActive' => false, 'role' => UserRole::Waiter, 'email' => 'changed@b.test', 'passwordHash' => 'new-hash'] as $field => $value) {
            $changed = clone $user;
            $changed->$field = $value;
            self::assertFalse($sessionUser->isEqualTo($changed));
        }
        (new UserChecker())->checkPreAuth($user);
        $user->isActive = false;
        $this->expectException(DisabledException::class);
        (new UserChecker())->checkPostAuth($user);
    }

    #[DataProvider('invalidLogins')]
    public function testLoginValidation(string $email, string $password): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        self::assertGreaterThan(0, count($validator->validate(new LoginInput($email, $password))));
    }

    public static function invalidLogins(): iterable
    {
        yield ['', 'password'];
        yield ['invalid', 'password'];
        yield ['a@b.test', ''];
        yield [str_repeat('a', 250) . '@b.test', 'password'];
        yield ['a@b.test', str_repeat('p', 4097)];
        yield ['é@b.test', 'password'];
    }

    public function testSuccessfulLoginRecordsUtcTime(): void
    {
        $user = new User('A', 'B', 'a@b.test', 'hash', UserRole::Waiter);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::once())->method('flush');
        $clock = new MockClock('2026-12-02T10:00:00+01:00');
        $listener = new LoginSuccessListener($manager, $clock);
        $event = new LoginSuccessEvent(
            $this->createStub(AuthenticatorInterface::class),
            new SelfValidatingPassport(new UserBadge($user->email, fn () => $user)),
            new UsernamePasswordToken($user, 'main', $user->getRoles()),
            new Request(),
            null,
            'main',
        );
        $listener($event);
        self::assertSame('2026-12-02T09:00:00+00:00', $user->lastLoginAt->format(DATE_ATOM));
    }
}
