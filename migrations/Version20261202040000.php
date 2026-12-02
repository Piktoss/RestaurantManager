<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Explicitly approved: NULL distinguishes an uncounted line from a zero count. */
final class Version20261202040000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow uncounted inventory lines without using zero as a sentinel.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL is required.');
        $this->addSql('ALTER TABLE inventory_item ALTER COLUMN counted_quantity DROP NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT EXISTS(SELECT 1 FROM inventory_item WHERE counted_quantity IS NULL)'), 'Cannot roll back while uncounted inventory lines remain; resolve them explicitly.');
        $this->addSql('ALTER TABLE inventory_item ALTER COLUMN counted_quantity SET NOT NULL');
    }
}
