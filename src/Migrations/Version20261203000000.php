<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds ic_advisors.appointment_url, an optional link for booking an appointment with the advisor.
 *
 * down() drops the column, so the links are lost. Back up before rolling back.
 *
 * Each step checks information_schema first, so it is safe to re-run.
 */
final class Version20261203000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add ic_advisors.appointment_url';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists()) {
            $this->warnIf(true, 'ic_advisors does not exist, skipping appointment_url');
            return;
        }
        if ($this->columnExists()) {
            $this->warnIf(true, 'ic_advisors.appointment_url already exists, skipping');
            return;
        }

        $this->addSql('ALTER TABLE ic_advisors ADD appointment_url VARCHAR(1024) DEFAULT NULL AFTER url');
    }

    public function down(Schema $schema): void
    {
        if (!$this->tableExists() || !$this->columnExists()) {
            $this->warnIf(true, 'ic_advisors.appointment_url does not exist, skipping');
            return;
        }

        $this->addSql('ALTER TABLE ic_advisors DROP COLUMN appointment_url');
    }

    private function tableExists(): bool
    {
        return (bool)$this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ic_advisors'"
        );
    }

    private function columnExists(): bool
    {
        return (bool)$this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ic_advisors' AND COLUMN_NAME = 'appointment_url'"
        );
    }
}
