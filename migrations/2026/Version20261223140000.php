<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223140000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'The restrictions for minors end at 14 instead of 16: clear the flag of users who are 14 or older';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    // Accounts whose parents did not consent keep the flag for now, like all their other restrictions.
    $this->addSql('UPDATE fos_user SET is_minor = 0 WHERE is_minor = 1 AND date_of_birth <= DATE_SUB(CURDATE(), INTERVAL 14 YEAR) AND consent_status NOT IN (\'pending\', \'revoked\')');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('UPDATE fos_user SET is_minor = 1 WHERE is_minor = 0 AND date_of_birth > DATE_SUB(CURDATE(), INTERVAL 16 YEAR)');
  }
}
