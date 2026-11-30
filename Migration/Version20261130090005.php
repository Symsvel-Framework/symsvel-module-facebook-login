<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130090005 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_facebook_login_fences');
        $table->addColumn('subject_hash', 'string', ['length' => 64]);
        $table->addColumn('blocked_before', 'bigint');
        $table->addColumn('expires_at', 'bigint');
        $table->setPrimaryKey(['subject_hash']);
        $table->addIndex(['expires_at'], 'idx_fb_fence_expiry');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_facebook_login_fences');
    }
}
