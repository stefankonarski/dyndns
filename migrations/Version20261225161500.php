<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225161500 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE admin_passkey ADD label VARCHAR(60) DEFAULT '' NOT NULL");
        $this->addSql('ALTER TABLE admin_passkey ADD last_used INTEGER DEFAULT NULL');
        $this->addSql('CREATE TABLE recovery_code (admin_id INTEGER NOT NULL, digest VARCHAR(64) NOT NULL, expires INTEGER DEFAULT NULL, PRIMARY KEY(admin_id, digest))');
        $this->addSql('CREATE TABLE admin_session (id VARCHAR(32) NOT NULL PRIMARY KEY, admin_id INTEGER NOT NULL, ip VARCHAR(64) NOT NULL, browser VARCHAR(180) NOT NULL, last_seen INTEGER NOT NULL)');
        $this->addSql('CREATE INDEX idx_session_admin ON admin_session (admin_id)');
        $this->addSql('CREATE TABLE security_event (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, admin_id INTEGER DEFAULT NULL, ip VARCHAR(64) NOT NULL, message VARCHAR(255) NOT NULL, created INTEGER NOT NULL, notify BOOLEAN NOT NULL)');
        $this->addSql('CREATE INDEX idx_event_created ON security_event (created)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE recovery_code');
        $this->addSql('DROP TABLE admin_session');
        $this->addSql('DROP TABLE security_event');
        $this->addSql('ALTER TABLE admin_passkey DROP COLUMN last_used');
        $this->addSql('ALTER TABLE admin_passkey DROP COLUMN label');
    }
}
