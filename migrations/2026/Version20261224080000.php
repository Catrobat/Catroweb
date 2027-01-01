<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224080000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'Mark remixes whose parent project was deleted and that have no remaining parent as remix roots';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->addSql('UPDATE program SET remix_root = 1 WHERE remix_root = 0 AND NOT EXISTS (SELECT 1 FROM program_remix_relation r WHERE r.descendant_id = program.id AND r.depth > 0)');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    // Cannot infer which deleted parents originally existed.
  }
}
