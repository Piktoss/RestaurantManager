<?php

declare(strict_types=1);

namespace App\Tests\Shared\DataFixtures;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;

final class ReproducibilityTest extends FixtureDatabaseTestCase
{
    public function testFreshDatabasesHaveIdenticalBusinessData(): void
    {
        $url = getenv('FIXTURE_COMPARISON_DATABASE_URL');
        self::assertNotFalse($url, 'Supply the actual second seeded test database URL, including its _test suffix.');
        $parser = new DsnParser(['postgresql' => 'pdo_pgsql']);
        $second = DriverManager::getConnection($parser->parse($url));
        try {
            $second->executeStatement("SET TIME ZONE 'UTC'");
            $this->database->executeStatement("SET TIME ZONE 'UTC'");
            self::assertMatchesRegularExpression('/^plan02_[a-z0-9_]+_test$/', $second->fetchOne('SELECT current_database()'));
            self::assertNotSame($this->database->fetchOne('SELECT current_database()'), $second->fetchOne('SELECT current_database()'));
            $firstSnapshot = BusinessSnapshot::capture($this->database);
            $secondSnapshot = BusinessSnapshot::capture($second);
            self::assertCount(22, $firstSnapshot);
            self::assertSame($firstSnapshot, $secondSnapshot);
            // Password salts really differ; canonical comparison excludes only hashes and generated identifiers.
            self::assertNotSame(
                $this->database->fetchFirstColumn('SELECT password FROM app_user ORDER BY email'),
                $second->fetchFirstColumn('SELECT password FROM app_user ORDER BY email'),
            );
        } finally {
            $second->close();
        }
    }
}
