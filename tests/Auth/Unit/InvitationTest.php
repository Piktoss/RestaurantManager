<?php

declare(strict_types=1);

namespace App\Tests\Auth\Unit;

use App\Auth\DTO\AccountDetailsInput;
use App\Auth\DTO\InviteEmployeeInput;
use App\Auth\Entity\User;
use App\Auth\Entity\UserInvitation;
use App\Auth\Enum\UserRole;
use App\Auth\Exception\InvitationDeliveryFailed;
use App\Auth\Service\InvitationMailer;
use App\Auth\Service\InvitationToken;
use App\Tests\Auth\Support\TestMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Validator\Validation;

final class InvitationTest extends TestCase
{
    private function invitation(): UserInvitation
    {
        $created = new \DateTimeImmutable('2026-12-02T12:00:00Z');

        return new UserInvitation('employee@example.test', UserRole::Chef, hash('sha256', 'digest-only'), new User('A', 'B', 'manager@example.test', 'hash', UserRole::Manager), $created->modify('+48 hours'), createdAt: $created);
    }

    public function testTokensUse32RandomBytesAndOnlyTheirDigestIsStored(): void
    {
        $generator = new InvitationToken();
        $first = $generator->generate();
        $second = $generator->generate();
        self::assertNotSame($first, $second);
        self::assertTrue(InvitationToken::isWellFormed($first));
        self::assertSame(32, strlen(base64_decode(strtr($first, '-_', '+/') . '=', true)));
        self::assertSame(hash('sha256', $first), InvitationToken::digest($first));
        self::assertNotSame($first, InvitationToken::digest($first));
        foreach (['', str_repeat('a', 42), str_repeat('a', 44), str_repeat('/', 43), str_repeat('a', 43) . "\n"] as $invalid) {
            self::assertFalse(InvitationToken::isWellFormed($invalid));
        }
    }

    public function testExpiryBoundaryAndLifecycleStatesWithAFixedClock(): void
    {
        $invitation = $this->invitation();
        $clock = new MockClock($invitation->expiresAt->modify('-1 second'));
        self::assertTrue($invitation->isUsableAt($clock->now()));
        $clock->modify('+1 second');
        self::assertFalse($invitation->isUsableAt($clock->now()));
        $clock->modify('-48 hours');
        foreach (['acceptedAt' => $clock->now(), 'revokedAt' => $clock->now(), 'role' => UserRole::Manager, 'email' => 'NONCANONICAL@EXAMPLE.TEST', 'acceptedBy' => $invitation->invitedBy] as $field => $value) {
            $changed = clone $invitation;
            $changed->$field = $value;
            self::assertFalse($changed->isUsableAt($clock->now()));
        }
    }

    #[DataProvider('invalidInputs')]
    public function testInvitationAndAccountInputValidation(object $input): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        self::assertGreaterThan(0, count($validator->validate($input)));
    }

    public static function invalidInputs(): iterable
    {
        yield [new InviteEmployeeInput('a@b.test', 'ROLE_MANAGER')];
        yield [new InviteEmployeeInput('a@b.test', 'CHEF')];
        yield [new InviteEmployeeInput('bad', 'ROLE_CHEF')];
        yield [new InviteEmployeeInput('', 'ROLE_WAITER')];
        yield [new InviteEmployeeInput('é@b.test', 'ROLE_WAITER')];
        yield [new AccountDetailsInput('', 'B', 'Password12345!', 'Password12345!')];
        yield [new AccountDetailsInput('A', '', 'Password12345!', 'Password12345!')];
        yield [new AccountDetailsInput('A', 'B', 'short', 'short')];
        yield [new AccountDetailsInput('A', 'B', 'Password12345!', 'different')];
        yield [new AccountDetailsInput('A', 'B', str_repeat('p', 129), str_repeat('p', 129))];
        yield [new AccountDetailsInput("A\nB", 'B', 'Password12345!', 'Password12345!')];
    }

    public function testBothEmployeeRolesAndValidAccountDetailsPassValidation(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        foreach (['ROLE_CHEF', 'ROLE_WAITER'] as $role) {
            $input = new InviteEmployeeInput(' EMPLOYEE@EXAMPLE.TEST ', $role);
            self::assertCount(0, $validator->validate($input));
            self::assertSame('employee@example.test', $input->email);
        }
        self::assertCount(0, $validator->validate(new AccountDetailsInput(' Amine ', 'El Idrissi', 'a long passphrase', 'a long passphrase')));
    }

    public function testMailContainsOnlyTheRecipientLinkFromTrustedConfiguration(): void
    {
        $mailer = new TestMailer();
        $invitation = $this->invitation();
        $token = (new InvitationToken())->generate();
        (new InvitationMailer($mailer, 'https://trusted.example/restaurant/', 'staff@trusted.example'))->deliver($invitation, $token);
        $message = $mailer->messages[0];
        self::assertSame($invitation->email, $message->getTo()[0]->getAddress());
        self::assertStringContainsString('https://trusted.example/restaurant/auth/invitations/accept#token=' . $token, $message->getTextBody());
        self::assertStringContainsString('04/12/2026 à 12:00 UTC', $message->getTextBody());
        self::assertStringNotContainsString($invitation->tokenHash, $message->toString());
        self::assertNull($message->getHtmlBody());
    }

    public function testDeliveryFailureDoesNotExposeTransportDiagnostics(): void
    {
        $invitation = $this->invitation();
        (new \ReflectionProperty($invitation, 'id'))->setValue($invitation, 42);
        $mailer = new TestMailer();
        $mailer->fail = true;
        try {
            (new InvitationMailer($mailer, 'https://trusted.example', 'staff@trusted.example'))->deliver($invitation, (new InvitationToken())->generate());
            self::fail('Transport failure must be reported.');
        } catch (InvitationDeliveryFailed $error) {
            self::assertSame(42, $error->invitationId);
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString('private diagnostics', $error->getMessage());
        }
    }

    #[DataProvider('invalidUrls')]
    public function testMailRejectsUntrustedUrlConfiguration(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new InvitationMailer(new TestMailer(), $url, 'staff@example.test');
    }

    public static function invalidUrls(): iterable
    {
        yield ['//example.test'];
        yield ['https://user:password@example.test'];
        yield ['https://example.test?redirect=evil'];
        yield ['https://example.test#fragment'];
        yield ['javascript:alert(1)'];
    }
}
