<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Parallel saves could store a project's custom translation of one language in several rows, each with some fields.
 * Reads used the oldest row only, so the oldest keeps, per field, the text that was saved last.
 */
final class Version20261219120000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'One custom translation per project and language';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $latest = static fn (string $field): string => "kept.{$field} = (SELECT t.{$field} FROM project_custom_translation t"
      ." WHERE t.project_id = kept.project_id AND t.language = kept.language AND t.{$field} IS NOT NULL ORDER BY t.id DESC LIMIT 1)";

    $this->addSql('UPDATE project_custom_translation kept JOIN (SELECT MIN(id) AS id FROM project_custom_translation'
      .' WHERE project_id IS NOT NULL GROUP BY project_id, language HAVING COUNT(*) > 1) duplicated ON duplicated.id = kept.id'
      .' SET '.$latest('name').', '.$latest('description').', '.$latest('credits'));
    $this->addSql('DELETE extra FROM project_custom_translation extra JOIN project_custom_translation kept'
      .' ON kept.project_id = extra.project_id AND kept.language = extra.language AND kept.id < extra.id');
    $this->addSql('CREATE UNIQUE INDEX uniq_project_custom_translation_language ON project_custom_translation (project_id, language)');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('DROP INDEX uniq_project_custom_translation_language ON project_custom_translation');
  }
}
