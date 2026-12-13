<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Parallel joins could store a membership twice. Of the rows of one studio and user, keep a banned one (removing
 * duplicates must not lift a ban), else an active admin, else an active member, then the oldest.
 */
final class Version20261213120000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'One membership per studio and user';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $rank = static fn (string $row): string => "CASE WHEN {$row}.status = 'banned' THEN 0 WHEN {$row}.status = 'active' AND {$row}.role = 'admin' THEN 1 WHEN {$row}.status = 'active' THEN 2 ELSE 3 END";

    $this->addSql('DELETE extra FROM studio_user extra JOIN studio_user kept ON kept.studio = extra.studio AND kept.user = extra.user'
      .' AND ('.$rank('kept').', kept.created_on, kept.id) < ('.$rank('extra').', extra.created_on, extra.id)');
    $this->addSql('CREATE UNIQUE INDEX unique_studio_user ON studio_user (studio, user)');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('DROP INDEX unique_studio_user ON studio_user');
  }
}
