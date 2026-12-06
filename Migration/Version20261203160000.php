<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Business links and durable intents owned exclusively by Users. */
final class Version20261203160000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $links = $schema->createTable('symsvel_user_avatars');
        $links->addColumn('user_id', 'integer');
        $links->addColumn('document_id', 'string', ['length' => 32]);
        $links->setPrimaryKey(['user_id']);
        $links->addUniqueIndex(['document_id'], 'uniq_user_avatar_document');
        $links->addForeignKeyConstraint('symsvel_users', ['user_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_user_avatar_owner');
        $links->addForeignKeyConstraint('symsvel_documents', ['document_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_user_avatar_document');

        // An intent must outlive a removed user and detached document. These
        // identifiers are recovery evidence, not live business references.
        $operations = $schema->createTable('symsvel_user_avatar_operations');
        $operations->addColumn('id', 'string', ['length' => 32]);
        $operations->addColumn('user_id', 'integer');
        $operations->addColumn('phase', 'string', ['length' => 16]);
        $operations->addColumn('document_id', 'string', ['length' => 32, 'notnull' => false]);
        $operations->addColumn('created_at', 'datetime_immutable');
        $operations->setPrimaryKey(['id']);
        $operations->addIndex(['user_id', 'phase'], 'idx_user_avatar_operations_owner');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_user_avatar_operations');
        $schema->dropTable('symsvel_user_avatars');
    }
}
