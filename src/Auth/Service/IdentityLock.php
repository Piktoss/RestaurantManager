<?php

declare(strict_types=1);

namespace App\Auth\Service;

use Doctrine\DBAL\Connection;

final readonly class IdentityLock
{
    public function __construct(private Connection $connection)
    {
    }

    public function managerLifecycle(): void
    {
        $this->requireTransaction();
        $this->connection->executeQuery('SELECT pg_advisory_xact_lock(33703, 1)')->free();
    }

    public function email(string $email): void
    {
        $this->requireTransaction();
        $this->connection->executeQuery('SELECT pg_advisory_xact_lock(33704, hashtext(?))', [EmailAddress::normalize($email)])->free();
    }

    private function requireTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Identity locks require an active transaction.');
        }
    }
}
