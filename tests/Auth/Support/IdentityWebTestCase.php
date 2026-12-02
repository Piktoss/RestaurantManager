<?php

declare(strict_types=1);

namespace App\Tests\Auth\Support;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Uses only an opt-in, disposable PostgreSQL database, never a rollback wrapper. */
abstract class IdentityWebTestCase extends WebTestCase
{
    private array $databaseEnvironment = [];

    protected function setUp(): void
    {
        if (getenv('IDENTITY_DATABASE_TESTS') !== '1') {
            self::markTestSkipped('Set IDENTITY_DATABASE_TESTS=1 and select a migrated plan03_*_test PostgreSQL database.');
        }

        foreach (['process' => getenv('DATABASE_URL'), 'server' => $_SERVER['DATABASE_URL'] ?? null, 'env' => $_ENV['DATABASE_URL'] ?? null] as $key => $value) {
            $this->databaseEnvironment[$key] = $value;
        }
        $url = getenv('IDENTITY_DATABASE_URL') ?: getenv('DATABASE_URL');
        if (!$url || !preg_match('~/plan03_[a-z0-9_]+(?:\?|$)~', $url)) {
            self::fail('An explicit plan03_ database URL is required before booting the kernel.');
        }
        putenv('DATABASE_URL=' . $url);
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $url;

        self::bootKernel();
        $db = $this->database();
        self::assertSame('pdo_pgsql', $db->getParams()['driver']);
        self::assertMatchesRegularExpression('/^plan03_[a-z0-9_]+_test$/D', $db->fetchOne('SELECT current_database()'));
        $tables = $db->fetchFirstColumn("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'doctrine_migration_versions'");
        $db->executeStatement('TRUNCATE ' . implode(', ', array_map($db->getDatabasePlatform()->quoteSingleIdentifier(...), $tables)) . ' RESTART IDENTITY CASCADE');
        self::getContainer()->get('cache.rate_limiter')->clear();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->databaseEnvironment !== []) {
            $original = $this->databaseEnvironment['process'];
            putenv($original === false ? 'DATABASE_URL' : 'DATABASE_URL=' . $original);
            foreach (['server', 'env'] as $key) {
                if ($key === 'server') {
                    unset($_SERVER['DATABASE_URL']);
                    if ($this->databaseEnvironment[$key] !== null) {
                        $_SERVER['DATABASE_URL'] = $this->databaseEnvironment[$key];
                    }
                } else {
                    unset($_ENV['DATABASE_URL']);
                    if ($this->databaseEnvironment[$key] !== null) {
                        $_ENV['DATABASE_URL'] = $this->databaseEnvironment[$key];
                    }
                }
            }
        }
    }

    protected function database(): Connection
    {
        return self::getContainer()->get('doctrine')->getConnection();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }

    protected function staff(UserRole $role = UserRole::Manager, string $email = 'manager@identity.test', bool $active = true): User
    {
        $user = new User('Amine', 'Test', $email, '', $role, $active);
        $user->passwordHash = self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'IdentityPassword123!');
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        return $user;
    }

    protected function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return self::createClient();
    }

    protected function login(KernelBrowser $client, string $email = 'manager@identity.test', string $password = 'IdentityPassword123!'): void
    {
        $client->request('GET', '/auth/login');
        $csrf = $this->json($client)['csrfToken'];
        $client->request('POST', '/auth/login', ['email' => $email, 'password' => $password, '_csrf_token' => $csrf]);
    }

    protected function json(KernelBrowser $client): array
    {
        return json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
