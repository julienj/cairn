<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * An import may bring what someone wrote without giving them an
 * account: an issue and a comment then have no author but a name, and
 * a file no uploader.
 */
final class Version20261208123953 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let an imported issue, comment or file have no account behind it';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE attachment ALTER uploaded_by_id DROP NOT NULL');
        $this->addSql('ALTER TABLE comment ADD author_name VARCHAR(200) DEFAULT NULL');
        $this->addSql('ALTER TABLE issue ADD author_name VARCHAR(200) DEFAULT NULL');
        $this->addSql('ALTER TABLE issue ALTER author_id DROP NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE attachment ALTER uploaded_by_id SET NOT NULL');
        $this->addSql('ALTER TABLE comment DROP author_name');
        $this->addSql('ALTER TABLE issue DROP author_name');
        $this->addSql('ALTER TABLE issue ALTER author_id SET NOT NULL');
    }
}
