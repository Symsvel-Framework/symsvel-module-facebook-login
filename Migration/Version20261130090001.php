<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Isolated identity storage. Users foreign keys are added by a future integration migration. */
final class Version20261130090001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_facebook_login_identities');
        $table->addColumn('subject_hash', 'string', ['length' => 64]);
        $table->addColumn('user_id', 'integer');
        $table->addColumn('linked_at', 'bigint');
        $table->setPrimaryKey(['subject_hash']);
        $table->addUniqueIndex(['user_id'], 'uniq_facebook_login_user');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_facebook_login_identities');
    }
}
