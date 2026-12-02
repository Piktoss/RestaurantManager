<?php

declare(strict_types=1);

namespace App\Tests\Shared\Support;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Committed integration tests, isolated from both fixture and identity databases. */
abstract class BusinessTestCase extends KernelTestCase
{
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (getenv('BUSINESS_DATABASE_TESTS') !== '1') {
            self::markTestSkipped('Opt in with BUSINESS_DATABASE_TESTS=1 and a migrated plan04_*_test PostgreSQL database.');
        }
        $url = getenv('BUSINESS_DATABASE_URL');
        self::assertIsString($url);
        self::assertMatchesRegularExpression('~/plan04_[a-z0-9_]+(?:\?|$)~D', $url);
        $this->previousEnvironment = [getenv('DATABASE_URL'), $_SERVER['DATABASE_URL'] ?? null, $_ENV['DATABASE_URL'] ?? null];
        putenv('DATABASE_URL='.$url);
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $url;
        self::bootKernel();
        self::assertSame('pdo_pgsql', $this->db()->getParams()['driver']);
        self::assertMatchesRegularExpression('/^plan04_[a-z0-9_]+_test$/D', $this->db()->fetchOne('SELECT current_database()'));
        $tables = $this->db()->fetchFirstColumn("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'doctrine_migration_versions'");
        $this->db()->executeStatement('TRUNCATE '.implode(', ', array_map($this->db()->getDatabasePlatform()->quoteSingleIdentifier(...), $tables)).' RESTART IDENTITY CASCADE');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->previousEnvironment !== []) {
            [$process, $server, $env] = $this->previousEnvironment;
            putenv($process === false ? 'DATABASE_URL' : 'DATABASE_URL='.$process);
            unset($_SERVER['DATABASE_URL'], $_ENV['DATABASE_URL']);
            if ($server !== null) {
                $_SERVER['DATABASE_URL'] = $server;
            }
            if ($env !== null) {
                $_ENV['DATABASE_URL'] = $env;
            }
        }
    }

    protected function em(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }

    protected function db(): Connection
    {
        return self::getContainer()->get('doctrine')->getConnection();
    }

    protected function staff(UserRole $role = UserRole::Manager): User
    {
        $user = new User('Test', $role->value, strtolower($role->value).'@business.test', 'unused-test-hash', $role);
        $this->save($user);

        return $user;
    }

    protected function save(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
    }
}
