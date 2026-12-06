<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130090004 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_facebook_login_receipts');
        $table->addColumn('event_hash', 'string', ['length' => 64]);
        $table->addColumn('code_hash', 'string', ['length' => 64]);
        $table->addColumn('expires_at', 'bigint');
        $table->setPrimaryKey(['event_hash']);
        $table->addUniqueIndex(['code_hash'], 'uniq_fb_receipt_code');
        $table->addIndex(['expires_at'], 'idx_fb_receipt_expiry');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_facebook_login_receipts');
    }
}
