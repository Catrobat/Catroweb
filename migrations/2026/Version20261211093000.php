<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * gesdinet/jwt-refresh-token-bundle 3 maps two new columns on every refresh token (its UPGRADE-3.0.md). Without them
 * every login fails. Both are nullable: existing tokens keep working as tokens without a family.
 */
final class Version20261211093000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'Refresh token families (gesdinet/jwt-refresh-token-bundle 3)';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE refresh_tokens ADD family VARCHAR(32) DEFAULT NULL, ADD family_valid DATETIME DEFAULT NULL');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE refresh_tokens DROP family, DROP family_valid');
  }
}
