<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Removal guard; executes before any destructive module migration. */
final class Version20261130100002 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // No schema change. Previously qualified migrations remain immutable.
    }

    public function down(Schema $schema): void
    {
        // Keep a stable machine-readable diagnostic for the native runner.
        $this->abortIf(
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_identities') !== 0,
            'facebook-login.removal.linked_accounts',
        );
        $enabled = $this->connection->fetchOne('SELECT value FROM symsvel_settings WHERE setting_key = ?', ['facebook-login.enabled']);
        $this->abortIf($enabled !== false && $enabled !== '0', 'facebook-login.removal.enabled');
        $this->abortIf(
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_receipts WHERE expires_at > ?', [time()]) !== 0,
            'facebook-login.removal.active_receipts',
        );
    }
}
