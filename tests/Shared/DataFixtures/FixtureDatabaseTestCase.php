<?php

declare(strict_types=1);

namespace App\Tests\Shared\DataFixtures;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Acceptance checks run against an explicitly selected, already seeded disposable database. */
abstract class FixtureDatabaseTestCase extends KernelTestCase
{
    protected Connection $database;

    protected function setUp(): void
    {
        if (getenv('FIXTURE_DATABASE_TESTS') !== '1') {
            self::markTestSkipped('Set FIXTURE_DATABASE_TESTS=1 with a disposable, migrated and seeded test database.');
        }

        self::bootKernel();
        $this->database = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame('pdo_pgsql', $this->database->getParams()['driver']);
        self::assertMatchesRegularExpression('/^plan02_[a-z0-9_]+_test$/', $this->database->fetchOne('SELECT current_database()'));
        // Every test, including availability mutations, rolls back to the fixture state.
        $this->database->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->isTransactionActive()) {
            $this->database->rollBack();
        }

        parent::tearDown();
    }

    protected function assertNoRows(string $sql): void
    {
        self::assertSame([], $this->database->fetchAllAssociative($sql));
    }
}
