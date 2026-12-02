<?php

declare(strict_types=1);

namespace App\Tests\Shared\Support;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

trait ConcurrentBusinessOperations
{
    /**
     * Setup must be committed before the caller takes the business barrier lock.
     *
     * @param list<array<string, mixed>> $operations
     * @return list<array{status: string, message?: string}>
     */
    protected function raceBusinessOperations(Connection $database, array $operations): array
    {
        Assert::assertGreaterThanOrEqual(2, count($operations));
        Assert::assertTrue($database->isTransactionActive(), 'The caller must hold the transaction-scoped business barrier.');
        $processes = [];

        try {
            foreach ($operations as $operation) {
                $name = 'plan04_'.bin2hex(random_bytes(8));
                $operation['name'] = $name;
                $process = new Process(
                    [PHP_BINARY, '-d', 'extension=pdo_pgsql', __DIR__.'/business_worker.php'],
                    dirname(__DIR__, 3),
                    ['APP_ENV' => 'test', 'DATABASE_URL' => getenv('DATABASE_URL')],
                    timeout: 15,
                );
                $process->setInput(json_encode($operation, JSON_THROW_ON_ERROR));
                $process->start();
                $processes[$name] = $process;
            }

            $placeholders = implode(', ', array_fill(0, count($processes), '?'));
            $deadline = microtime(true) + 10;
            $waiting = 0;
            do {
                $database->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
                $waiting = (int) $database->fetchOne(
                    'SELECT count(DISTINCT a.pid) FROM pg_stat_activity a '
                    .'JOIN pg_locks l ON l.pid = a.pid '
                    .'WHERE a.application_name IN ('.$placeholders.') '
                    ."AND a.wait_event = 'advisory' AND l.locktype = 'advisory' "
                    .'AND l.classid = 33705 AND l.objid = 1 AND l.objsubid = 2 AND NOT l.granted',
                    array_keys($processes),
                );
                if ($waiting === count($processes)) {
                    break;
                }
                foreach ($processes as $process) {
                    if (!$process->isRunning()) {
                        Assert::fail('A business worker exited before reaching the barrier: '.$process->getErrorOutput().$process->getOutput());
                    }
                }
            } while (microtime(true) < $deadline);

            Assert::assertSame(count($processes), $waiting, 'Every worker must contend for the real (33705, 1) PostgreSQL advisory lock.');
            $database->commit();

            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                Assert::assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                Assert::assertIsArray($result);
                Assert::assertArrayHasKey('status', $result);
                $results[] = $result;
            }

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
