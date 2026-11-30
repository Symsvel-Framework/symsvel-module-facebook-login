<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130090003 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $schema->getTable('symsvel_facebook_login_identities')
            ->addForeignKeyConstraint('symsvel_users', ['user_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_facebook_login_identity_user');
        $schema->getTable('symsvel_facebook_login_attempts')
            ->addForeignKeyConstraint('symsvel_users', ['user_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_facebook_login_attempt_user');
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('symsvel_facebook_login_attempts')->removeForeignKey('fk_facebook_login_attempt_user');
        $schema->getTable('symsvel_facebook_login_identities')->removeForeignKey('fk_facebook_login_identity_user');
    }
}
