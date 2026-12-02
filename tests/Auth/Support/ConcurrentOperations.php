<?php

declare(strict_types=1);

namespace App\Tests\Auth\Support;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

trait ConcurrentOperations
{
    /** The caller holds a barrier lock; both real operations must block on it before release. */
    protected function race(Connection $database, array $operations): array
    {
        $processes = [];
        try {
            foreach ($operations as $operation) {
                $name = 'plan03_' . bin2hex(random_bytes(8));
                $operation['name'] = $name;
                $process = new Process([PHP_BINARY, '-d', 'extension=pdo_pgsql', __DIR__ . '/identity_worker.php'], dirname(__DIR__, 3), ['APP_ENV' => 'test', 'DATABASE_URL' => getenv('DATABASE_URL')], timeout: 15);
                $process->setInput(json_encode($operation, JSON_THROW_ON_ERROR));
                $process->start();
                $processes[$name] = $process;
            }
            $deadline = microtime(true) + 10;
            do {
                $database->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
                $waiting = (int) $database->fetchOne("SELECT count(*) FROM pg_stat_activity WHERE application_name IN (?, ?) AND wait_event = 'advisory'", array_keys($processes));
                if ($waiting === count($processes)) {
                    break;
                }
                foreach ($processes as $process) {
                    if (!$process->isRunning()) {
                        Assert::fail($process->getErrorOutput() . $process->getOutput());
                    }
                }
            } while (microtime(true) < $deadline);
            Assert::assertSame(count($processes), $waiting, 'Both processes must contend for the real PostgreSQL advisory lock.');
            $database->commit();
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                Assert::assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = $process->getOutput();
            }
            sort($results);

            return $results;
        } finally {
            if ($database->isTransactionActive()) {
                $database->rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
        }
    }
}
