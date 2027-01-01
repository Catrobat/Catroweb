<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Parallel requests could store the same project or join request twice. Keep one row per (studio, program)
 * and one row per (studio, user), preferring approved/joined over pending, and pending before declined, then oldest.
 */
final class Version20261224200000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'One entry per studio and project, and one join request per studio and user';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->addSql('DELETE extra FROM studio_program extra JOIN studio_program kept ON kept.studio = extra.studio AND kept.program = extra.program'
      .' AND (kept.created_on, kept.id) < (extra.created_on, extra.id)');
    $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS unique_studio_program ON studio_program (studio, program)');

    $rank = static fn (string $row): string => "CASE WHEN {$row}.status IN ('approved', 'joined') THEN 0 WHEN {$row}.status = 'pending' THEN 1 ELSE 2 END";
    $this->addSql('DELETE extra FROM studio_join_requests extra JOIN studio_join_requests kept ON kept.studio = extra.studio AND kept.user = extra.user'
      .' AND ('.$rank('kept').', kept.created_at, kept.id) < ('.$rank('extra').', extra.created_at, extra.id)');
    $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS unique_studio_join_request ON studio_join_requests (studio, user)');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('DROP INDEX IF EXISTS unique_studio_program ON studio_program');
    $this->addSql('DROP INDEX IF EXISTS unique_studio_join_request ON studio_join_requests');
  }
}
