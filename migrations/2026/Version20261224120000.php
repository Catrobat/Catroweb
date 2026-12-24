<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Parallel requests (a double click) could store a project twice in a studio, or a user's join request twice. Of the
 * rows of one studio and project the oldest stays. Of the join requests of one studio and user a decided one stays
 * (an admin's answer must not be lost, and a pending twin of it would ask again), else the oldest.
 */
final class Version20261224120000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'One entry per studio and project, one join request per studio and user';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->addSql('DELETE extra FROM studio_program extra JOIN studio_program kept ON kept.studio = extra.studio AND kept.program = extra.program'
      .' AND (kept.created_on, kept.id) < (extra.created_on, extra.id)');
    $this->addSql('CREATE UNIQUE INDEX unique_studio_program ON studio_program (studio, program)');

    $rank = static fn (string $row): string => "CASE WHEN {$row}.status IN ('approved', 'joined') THEN 0 WHEN {$row}.status = 'declined' THEN 1 ELSE 2 END";

    $this->addSql('DELETE extra FROM studio_join_requests extra JOIN studio_join_requests kept ON kept.studio = extra.studio AND kept.user = extra.user'
      .' AND ('.$rank('kept').', kept.created_at, kept.id) < ('.$rank('extra').', extra.created_at, extra.id)');
    $this->addSql('CREATE UNIQUE INDEX unique_studio_join_request ON studio_join_requests (studio, user)');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('DROP INDEX unique_studio_join_request ON studio_join_requests');
    $this->addSql('DROP INDEX unique_studio_program ON studio_program');
  }
}
