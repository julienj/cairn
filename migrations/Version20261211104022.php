<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The widget lists the issues already reported from a page: the page a
 * report was made on leaves its JSON for a column of its own, which an
 * index finds. The reports there are get theirs, named as
 * TechnicalReport::address() names a page: without parameters, fragment
 * nor the slash it ends with.
 */
final class Version20261211104022 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the page an issue was reported from beside its report';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issue_report ADD page VARCHAR(400) DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE
              issue_report
            SET
              page = left(rtrim((regexp_match(btrim(data -> 'page' ->> 'url'), '^https?://[^/?#]+[^?#]*', 'i'))[1], '/'), 400)
        SQL);
        $this->addSql('CREATE INDEX idx_issue_report_page ON issue_report (page)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_issue_report_page');
        $this->addSql('ALTER TABLE issue_report DROP page');
    }
}
