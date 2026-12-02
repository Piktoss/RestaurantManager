<?php

declare(strict_types=1);

namespace App\Tests\Auth\Functional;

use App\Auth\Enum\UserRole;
use App\Tests\Auth\Support\IdentityWebTestCase;
use App\Tests\Auth\Support\TestMailer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class InvitationTest extends IdentityWebTestCase
{
    private function acceptanceInput(string $token, string $csrf): array
    {
        return [
            'token' => $token, '_csrf_token' => $csrf, 'firstName' => 'Salma', 'lastName' => 'Idrissi',
            'password' => 'LongStaffPassword123!', 'passwordConfirmation' => 'LongStaffPassword123!',
        ];
    }

    private function managementTokens(KernelBrowser $client): array
    {
        $client->request('GET', '/auth/management/csrf');
        self::assertResponseIsSuccessful();

        return $this->json($client);
    }

    private function tokenFromEmail(): string
    {
        self::assertEmailCount(1);
        self::assertEmailIsNotQueued(self::getMailerEvent());
        preg_match('/#token=([A-Za-z0-9_-]{43})/', self::getMailerMessage()->getTextBody(), $matches);
        self::assertCount(2, $matches);

        return $matches[1];
    }

    public function testManagerInviteAndAnonymousAcceptanceUseRealHttpAndIgnoreIdentityTampering(): void
    {
        $manager = $this->staff();
        $client = $this->browser();
        $this->login($client);
        $tokens = $this->managementTokens($client);
        $client->enableProfiler();
        $client->request('POST', '/auth/invitations', [
            'email' => ' Staff@Identity.Test ', 'role' => 'ROLE_WAITER', '_csrf_token' => $tokens['inviteToken'], 'invitedBy' => 999,
        ]);
        self::assertResponseStatusCodeSame(201);
        $token = $this->tokenFromEmail();
        $invitationId = $this->json($client)['id'];
        self::assertNull($client->getProfile());
        self::assertSame($manager->getId(), $this->database()->fetchOne('SELECT invited_by_id FROM user_invitation'));
        self::assertStringNotContainsString($token, $client->getResponse()->getContent());
        self::assertStringNotContainsString('tokenHash', $client->getResponse()->getContent());
        self::assertEmailTextBodyContains(self::getMailerMessage(), 'http://localhost/auth/invitations/accept#token=');
        $client->restart();
        $client->request('GET', '/auth/invitations/accept');
        self::assertResponseIsSuccessful();
        $csrf = $this->json($client)['csrfToken'];
        self::assertSame(1, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user'));
        self::assertNull($this->database()->fetchOne('SELECT accepted_at FROM user_invitation'));
        $client->request('POST', '/auth/invitations/accept', $this->acceptanceInput($token, $csrf) + [
            'email' => 'attacker@identity.test', 'role' => 'ROLE_MANAGER', 'isActive' => false, 'acceptedBy' => $manager->getId(),
        ]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('/auth/login', $this->json($client)['login']);
        self::assertSame('WAITER', $this->database()->fetchOne("SELECT role FROM app_user WHERE email = 'staff@identity.test'"));
        self::assertSame(0, (int) $this->database()->fetchOne("SELECT count(*) FROM app_user WHERE email = 'attacker@identity.test'"));
        $client->request('GET', '/auth/session');
        self::assertResponseRedirects('http://localhost/auth/login');
        $this->login($client, 'staff@identity.test', 'LongStaffPassword123!');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/auth/invitations/accept');
        $csrf = $this->json($client)['csrfToken'];
        $client->request('POST', '/auth/invitations/accept', $this->acceptanceInput($token, $csrf));
        self::assertResponseStatusCodeSame(400);
        self::assertSame('Invitation invalide ou indisponible.', $this->json($client)['message']);
    }

    public function testChefAndWaiterCannotInviteOrRevokeEvenWithForgedRolesAndActors(): void
    {
        $manager = $this->staff();
        $this->staff(UserRole::Chef, 'chef@identity.test');
        $this->staff(UserRole::Waiter, 'waiter@identity.test');
        $client = $this->browser();
        foreach (['chef', 'waiter'] as $name) {
            $this->login($client, $name . '@identity.test');
            $client->request('POST', '/auth/invitations', ['email' => 'staff@identity.test', 'role' => 'ROLE_MANAGER', 'invitedBy' => $manager->getId(), '_csrf_token' => 'forged']);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/auth/invitations/1/revoke', ['actorId' => $manager->getId(), '_csrf_token' => 'forged']);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(0, (int) $this->database()->fetchOne('SELECT count(*) FROM user_invitation'));
    }

    public function testAnonymousCannotInviteAndThereIsNoPublicRegistration(): void
    {
        $client = $this->browser();
        $client->request('POST', '/auth/invitations', ['role' => 'ROLE_MANAGER']);
        self::assertResponseRedirects('http://localhost/auth/login');
        foreach (['/register', '/registration', '/auth/register', '/auth/signup'] as $path) {
            foreach (['GET', 'POST'] as $method) {
                $client->request($method, $path);
                self::assertResponseStatusCodeSame(404);
            }
        }
    }

    public function testInvitationInputAndCsrfValidationCannotCreateAManager(): void
    {
        $this->staff();
        $client = $this->browser();
        $this->login($client);
        $csrf = $this->managementTokens($client)['inviteToken'];
        foreach ([null, 'invalid'] as $invalid) {
            $client->request('POST', '/auth/invitations', ['email' => 'staff@identity.test', 'role' => 'ROLE_CHEF', '_csrf_token' => $invalid]);
            self::assertResponseStatusCodeSame(403);
        }
        foreach ([['staff@identity.test', 'ROLE_MANAGER'], ['invalid', 'ROLE_CHEF'], ['staff@identity.test', 'MANAGER']] as [$email, $role]) {
            $client->request('POST', '/auth/invitations', ['email' => $email, 'role' => $role, '_csrf_token' => $csrf]);
            self::assertResponseStatusCodeSame(422);
        }
        $client->request('POST', '/auth/invitations', ['email' => ['array'], 'role' => 'ROLE_CHEF', '_csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, (int) $this->database()->fetchOne('SELECT count(*) FROM user_invitation'));
        $client->request('POST', '/auth/invitations', ['email' => ' MANAGER@IDENTITY.TEST ', 'role' => 'ROLE_CHEF', '_csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(409);
    }

    public function testAcceptanceRequiresCsrfValidNamesAndMatchingStrongPasswords(): void
    {
        $this->staff();
        $client = $this->browser();
        $this->login($client);
        $csrf = $this->managementTokens($client)['inviteToken'];
        $client->request('POST', '/auth/invitations', ['email' => 'staff@identity.test', 'role' => 'ROLE_CHEF', '_csrf_token' => $csrf]);
        $token = $this->tokenFromEmail();
        $client->restart();
        $client->request('GET', '/auth/invitations/accept');
        $csrf = $this->json($client)['csrfToken'];
        foreach (['', 'wrong'] as $invalidCsrf) {
            $client->request('POST', '/auth/invitations/accept', $this->acceptanceInput($token, $invalidCsrf));
            self::assertResponseStatusCodeSame(403);
        }
        foreach ([
            ['firstName' => ''], ['lastName' => ''], ['password' => 'short', 'passwordConfirmation' => 'short'], ['passwordConfirmation' => 'mismatch'],
        ] as $changes) {
            $client->request('POST', '/auth/invitations/accept', array_replace($this->acceptanceInput($token, $csrf), $changes));
            self::assertResponseStatusCodeSame(422);
            self::assertStringNotContainsString('LongStaffPassword123!', $client->getResponse()->getContent());
        }
        $client->request('POST', '/auth/invitations/accept', array_replace($this->acceptanceInput($token, $csrf), ['token' => ['array']]));
        self::assertResponseStatusCodeSame(400);
        self::assertSame(1, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user'));
        self::assertNull($this->database()->fetchOne('SELECT accepted_at FROM user_invitation'));
    }

    public function testResendAndManagerRevocationInvalidateTokensWithTheSameSafeResponse(): void
    {
        $this->staff();
        $client = $this->browser();
        $this->login($client);
        $tokens = $this->managementTokens($client);
        $client->request('POST', '/auth/invitations', ['email' => 'staff@identity.test', 'role' => 'ROLE_CHEF', '_csrf_token' => $tokens['inviteToken']]);
        $oldToken = $this->tokenFromEmail();
        $client->request('POST', '/auth/invitations', ['email' => 'staff@identity.test', 'role' => 'ROLE_WAITER', '_csrf_token' => $tokens['inviteToken']]);
        $newToken = $this->tokenFromEmail();
        $id = $this->json($client)['id'];
        $client->request('POST', '/auth/invitations/' . $id . '/revoke', ['_csrf_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/auth/invitations/' . $id . '/revoke', ['_csrf_token' => $tokens['revokeToken']]);
        self::assertResponseStatusCodeSame(204);
        $client->restart();
        $client->request('GET', '/auth/invitations/accept');
        $csrf = $this->json($client)['csrfToken'];
        foreach ([$oldToken, $newToken, 'bad', str_repeat('x', 43)] as $token) {
            $client->request('POST', '/auth/invitations/accept', $this->acceptanceInput($token, $csrf));
            self::assertResponseStatusCodeSame(400);
            self::assertSame(['message' => 'Invitation invalide ou indisponible.'], $this->json($client));
        }
        self::assertSame(1, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user'));
    }

    public function testHostHeaderCannotControlTheInvitationLink(): void
    {
        $this->staff();
        $client = $this->browser();
        $client->setServerParameter('HTTP_HOST', 'attacker.example');
        $this->login($client);
        $csrf = $this->managementTokens($client)['inviteToken'];
        $client->request('POST', '/auth/invitations', ['email' => 'staff@identity.test', 'role' => 'ROLE_CHEF', '_csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(201);
        self::assertEmailTextBodyContains(self::getMailerMessage(), 'http://localhost/auth/invitations/accept#token=');
        self::assertEmailTextBodyNotContains(self::getMailerMessage(), 'attacker.example');
    }

    public function testMailFailureReturns503AndManagerCanResend(): void
    {
        $this->staff();
        $client = $this->browser();
        $client->disableReboot();
        $this->login($client);
        $csrf = $this->managementTokens($client)['inviteToken'];
        $mailer = new TestMailer();
        $mailer->fail = true;
        self::getContainer()->set('mailer.mailer', $mailer);
        $client->request('POST', '/auth/invitations', ['email' => 'staff@identity.test', 'role' => 'ROLE_CHEF', '_csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(503);
        self::assertGreaterThan(0, $this->json($client)['id']);
        self::assertStringNotContainsString('private diagnostics', $client->getResponse()->getContent());
        self::assertSame(1, (int) $this->database()->fetchOne('SELECT count(*) FROM user_invitation'));
        $mailer->fail = false;
        $client->request('POST', '/auth/invitations', ['email' => 'staff@identity.test', 'role' => 'ROLE_CHEF', '_csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(201);
        self::assertCount(1, $mailer->messages);
        self::assertSame(1, (int) $this->database()->fetchOne('SELECT count(*) FROM user_invitation WHERE revoked_at IS NOT NULL'));
    }

    public function testManagerInvitationRateLimitIsEnforced(): void
    {
        $this->staff();
        $client = $this->browser();
        $this->login($client);
        $csrf = $this->managementTokens($client)['inviteToken'];
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $client->request('POST', '/auth/invitations', ['email' => 'staff@identity.test', 'role' => 'ROLE_CHEF', '_csrf_token' => $csrf]);
            self::assertResponseStatusCodeSame(201);
        }
        $client->request('POST', '/auth/invitations', ['email' => 'other@identity.test', 'role' => 'ROLE_CHEF', '_csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHasHeader('Retry-After');
        self::assertSame(10, (int) $this->database()->fetchOne('SELECT count(*) FROM user_invitation'));
    }

    public function testPublicAcceptanceRateLimitIsEnforced(): void
    {
        $client = $this->browser();
        $client->request('GET', '/auth/invitations/accept');
        $csrf = $this->json($client)['csrfToken'];
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $client->request('POST', '/auth/invitations/accept', $this->acceptanceInput(str_repeat('x', 43), $csrf));
            self::assertResponseStatusCodeSame(400);
        }
        $client->request('POST', '/auth/invitations/accept', $this->acceptanceInput(str_repeat('x', 43), $csrf));
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHasHeader('Retry-After');
    }
}
