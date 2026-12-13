<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sessions end with a DELETE by username. Without an index it reads and locks every refresh token until the
 * transaction ends, so other sign-ins wait.
 */
final class Version20261213080000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'Index refresh tokens by username';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->addSql('CREATE INDEX refresh_token_username_idx ON refresh_tokens (username)');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('DROP INDEX refresh_token_username_idx ON refresh_tokens');
  }
}
