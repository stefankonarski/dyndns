<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225153000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE admin_user ADD totp_secret CLOB DEFAULT NULL');
        $this->addSql('ALTER TABLE admin_user ADD totp_step INTEGER DEFAULT NULL');
        $this->addSql('ALTER TABLE admin_user ADD security_version INTEGER DEFAULT 0 NOT NULL');
        $this->addSql('CREATE TABLE admin_passkey (id VARCHAR(64) PRIMARY KEY NOT NULL, admin_id INTEGER NOT NULL REFERENCES admin_user(id) ON DELETE CASCADE, host VARCHAR(255) NOT NULL, record CLOB NOT NULL, created_at DATETIME NOT NULL)');
        $this->addSql('CREATE INDEX idx_passkey_admin ON admin_passkey (admin_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE admin_passkey');
        $this->addSql('ALTER TABLE admin_user DROP COLUMN security_version');
        $this->addSql('ALTER TABLE admin_user DROP COLUMN totp_step');
        $this->addSql('ALTER TABLE admin_user DROP COLUMN totp_secret');
    }
}
