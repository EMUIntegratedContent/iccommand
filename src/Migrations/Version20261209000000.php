<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lets an emergency device be in or next to a parking lot, as well as (or instead of) a building:
 * adds map_emergency.parking_id, a nullable foreign key to map_parking. Deleting a parking lot
 * leaves its devices in place with parking_id set to NULL.
 *
 * down() drops the column, so which lot each device was in is lost. Back up before rolling back.
 *
 * Each step checks information_schema first, so it is safe to re-run.
 */
final class Version20261209000000 extends AbstractMigration
{
    private const INDEX = 'IDX_83B55640F17B2DD';
    private const FK = 'FK_83B55640F7F171DE';

    public function getDescription(): string
    {
        return 'Add map_emergency.parking_id (emergency device to parking lot)';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists('map_emergency') || !$this->tableExists('map_parking')) {
            $this->warnIf(true, 'map_emergency or map_parking does not exist, skipping parking_id');
            return;
        }
        if (!$this->columnExists()) {
            $this->addSql('ALTER TABLE map_emergency ADD parking_id INT DEFAULT NULL');
        } else {
            $this->warnIf(true, 'map_emergency.parking_id already exists, skipping column');
        }
        if (!$this->indexExists()) {
            $this->addSql('CREATE INDEX ' . self::INDEX . ' ON map_emergency (parking_id)');
        }
        if (!$this->foreignKeyExists()) {
            $this->addSql('ALTER TABLE map_emergency ADD CONSTRAINT ' . self::FK . ' FOREIGN KEY (parking_id) REFERENCES map_parking (id) ON DELETE SET NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$this->tableExists('map_emergency') || !$this->columnExists()) {
            $this->warnIf(true, 'map_emergency.parking_id does not exist, nothing to drop');
            return;
        }
        if ($this->foreignKeyExists()) {
            $this->addSql('ALTER TABLE map_emergency DROP FOREIGN KEY ' . self::FK);
        }
        if ($this->indexExists()) {
            $this->addSql('DROP INDEX ' . self::INDEX . ' ON map_emergency');
        }
        $this->addSql('ALTER TABLE map_emergency DROP COLUMN parking_id');
    }

    private function tableExists(string $table): bool
    {
        return (bool)$this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        );
    }

    private function columnExists(): bool
    {
        return (bool)$this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'map_emergency' AND COLUMN_NAME = 'parking_id'"
        );
    }

    private function indexExists(): bool
    {
        return (bool)$this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'map_emergency' AND INDEX_NAME = ?",
            [self::INDEX]
        );
    }

    private function foreignKeyExists(): bool
    {
        return (bool)$this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'map_emergency'
               AND CONSTRAINT_TYPE = 'FOREIGN KEY' AND CONSTRAINT_NAME = ?",
            [self::FK]
        );
    }
}
