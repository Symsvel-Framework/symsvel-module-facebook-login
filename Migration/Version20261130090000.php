<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130090000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_facebook_login_attempts');
        foreach (['state_hash', 'proof_hash', 'configuration_hash', 'quota_hash'] as $column) {
            $table->addColumn($column, 'string', ['length' => 64]);
        }
        $table->addColumn('mode', 'string', ['length' => 8]);
        $table->addColumn('user_id', 'integer', ['notnull' => false]);
        $table->addColumn('expires_at', 'bigint');
        $table->addColumn('consumed_at', 'bigint', ['notnull' => false]);
        $table->setPrimaryKey(['state_hash']);
        $table->addUniqueIndex(['quota_hash'], 'uniq_facebook_login_quota');
        $table->addIndex(['expires_at'], 'idx_facebook_login_expiry');
        $table->addIndex(['user_id'], 'idx_facebook_login_user');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_facebook_login_attempts');
    }
}
