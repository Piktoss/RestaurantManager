<?php

declare(strict_types=1);

namespace App\Tests\Auth\Functional;

use App\Auth\DataFixtures\UserFixtures;
use App\Auth\Enum\UserRole;
use App\Tests\Auth\Support\IdentityWebTestCase;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\Loader;
use Doctrine\Common\DataFixtures\Purger\ORMPurger;
use PHPUnit\Framework\Attributes\DataProvider;

final class AuthenticationTest extends IdentityWebTestCase
{
    #[DataProvider('roles')]
    public function testRealFirewallLoginForEveryRole(UserRole $role): void
    {
        $this->staff($role);
        $client = $this->browser();
        $client->request('GET', '/auth/session');
        self::assertResponseRedirects('http://localhost/auth/login');
        $client->request('GET', '/auth/login');
        $oldId = $client->getCookieJar()->get('MOCKSESSID')->getValue();
        $this->login($client, ' MANAGER@IDENTITY.TEST ');
        self::assertResponseIsSuccessful();
        self::assertNotSame($oldId, $client->getCookieJar()->get('MOCKSESSID')->getValue());
        $client->request('GET', '/auth/session');
        self::assertResponseIsSuccessful();
        self::assertSame(['ROLE_' . $role->value], $this->json($client)['roles']);
        self::assertNotNull($this->database()->fetchOne('SELECT last_login_at FROM app_user'));
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        self::assertStringNotContainsString('password', $client->getResponse()->getContent());
    }

    public static function roles(): iterable
    {
        foreach (UserRole::cases() as $role) {
            yield $role->name => [$role];
        }
    }

    public function testWrongUnknownAndInactiveCredentialsHaveTheSameResponseAndNoTimestamp(): void
    {
        $this->staff();
        $this->staff(UserRole::Waiter, 'inactive@identity.test', false);
        $client = $this->browser();
        $responses = [];
        foreach ([['manager@identity.test', 'wrong'], ['unknown@identity.test', 'wrong'], ['inactive@identity.test', 'IdentityPassword123!']] as [$email, $password]) {
            $this->login($client, $email, $password);
            self::assertResponseStatusCodeSame(401);
            $responses[] = $this->json($client);
        }
        self::assertSame($responses[0], $responses[1]);
        self::assertSame($responses[1], $responses[2]);
        self::assertSame(0, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user WHERE last_login_at IS NOT NULL'));
    }

    public function testMalformedInputAndCsrfAreRejected(): void
    {
        $this->staff();
        $client = $this->browser();
        foreach ([[], ['email' => ['array'], 'password' => 'p'], ['email' => 'invalid', 'password' => 'p'], ['email' => 'a@b.test', 'password' => ['array']], ['email' => 'a@b.test', 'password' => 'p', '_csrf_token' => ['array']]] as $input) {
            $client->request('POST', '/auth/login', $input);
            self::assertResponseStatusCodeSame(400);
        }
        foreach ([null, 'invalid'] as $csrf) {
            $client->request('POST', '/auth/login', ['email' => 'manager@identity.test', 'password' => 'IdentityPassword123!', '_csrf_token' => $csrf]);
            self::assertResponseStatusCodeSame(401);
        }
        self::assertNull($this->database()->fetchOne('SELECT last_login_at FROM app_user'));
    }

    public function testLogoutRequiresPostAndCsrfAndInvalidatesTheSession(): void
    {
        $this->staff();
        $client = $this->browser();
        $this->login($client);
        $client->request('GET', '/auth/session');
        $token = $this->json($client)['logoutCsrfToken'];
        $oldId = $client->getCookieJar()->get('MOCKSESSID')->getValue();
        $client->request('GET', '/auth/logout', ['_csrf_token' => $token]);
        self::assertResponseStatusCodeSame(405);
        $client->request('POST', '/auth/logout', ['_csrf_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/auth/session');
        self::assertResponseIsSuccessful();
        $client->request('POST', '/auth/logout', ['_csrf_token' => $token]);
        self::assertResponseRedirects('http://localhost/auth/login');
        $client->request('GET', '/auth/session');
        self::assertResponseRedirects('http://localhost/auth/login');
        $client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('MOCKSESSID', $oldId));
        $client->request('GET', '/auth/session');
        self::assertResponseRedirects('http://localhost/auth/login');
    }

    public function testDeactivationInvalidatesAnExistingSessionOnItsNextProtectedRequest(): void
    {
        $user = $this->staff();
        $client = $this->browser();
        $this->login($client);
        $this->database()->executeStatement('UPDATE app_user SET is_active = false WHERE id = ?', [$user->getId()]);
        $client->request('GET', '/auth/session');
        self::assertResponseRedirects('http://localhost/auth/login');
    }

    public function testSuccessfulLoginAdvancesTheTimestampAndFailedLoginPreservesIt(): void
    {
        $this->staff();
        $this->database()->executeStatement("UPDATE app_user SET last_login_at = '2020-01-01T00:00:00Z'");
        $client = $this->browser();
        $this->login($client);
        self::assertResponseIsSuccessful();
        $successful = $this->database()->fetchOne('SELECT last_login_at FROM app_user');
        self::assertGreaterThan(new \DateTimeImmutable('2020-01-01T00:00:00Z'), new \DateTimeImmutable($successful));
        $this->login($client, password: 'wrong');
        self::assertResponseStatusCodeSame(401);
        self::assertSame($successful, $this->database()->fetchOne('SELECT last_login_at FROM app_user'));
    }

    public function testLoginThrottlingIncludesEmailSpellingVariants(): void
    {
        $this->staff();
        $client = $this->browser();
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $this->login($client, $attempt % 2 ? 'MANAGER@IDENTITY.TEST' : 'manager@identity.test', 'wrong');
            self::assertResponseStatusCodeSame(401);
        }
        $this->login($client);
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('Retry-After', '60');
    }

    public function testAllPlan02FixtureCredentialsAuthenticate(): void
    {
        $manager = $this->entityManager();
        $loader = new Loader();
        foreach (glob(dirname(__DIR__, 3) . '/src/*/DataFixtures/*Fixtures.php') as $file) {
            $module = basename(dirname($file, 2));
            $class = 'App\\' . $module . '\\DataFixtures\\' . basename($file, '.php');
            $fixture = self::getContainer()->get($class);
            $loader->addFixture($fixture);
        }
        (new ORMExecutor($manager, new ORMPurger($manager)))->execute($loader->getFixtures());
        $client = $this->browser();
        foreach (UserFixtures::ACCOUNTS as [, , $email, $password, $role]) {
            $this->login($client, $email, $password);
            self::assertResponseIsSuccessful();
            $client->request('GET', '/auth/session');
            self::assertSame(['ROLE_' . $role->value], $this->json($client)['roles']);
            $client->request('POST', '/auth/logout', ['_csrf_token' => $this->json($client)['logoutCsrfToken']]);
        }
    }
}
