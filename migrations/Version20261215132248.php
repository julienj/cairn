<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The lines that keep both versions of a rewritten comment are for
 * internal users from now on, whatever the comment is: those written
 * before, when the comment was not private, become private as well, so
 * that a comment hidden from external users leaves them nothing.
 */
final class Version20261215132248 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the former texts of the comments rewritten so far for internal users';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE journal_entry SET private = true WHERE type = 'comment_edited' AND private = false");
    }

    public function down(Schema $schema): void
    {
        // Which of these lines were not private is not kept: they stay private.
    }
}
