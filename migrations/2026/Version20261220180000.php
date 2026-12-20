<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * SHARE-620: Android restore keys (several per account, never moved to another one) and the single-use challenges of
 * their ceremonies and of the WebView handoff.
 */
final class Version20261220180000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'Restore credentials and their challenges';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->addSql('CREATE TABLE restore_credential (
      id INT AUTO_INCREMENT NOT NULL,
      user_id CHAR(36) NOT NULL,
      credential_id VARCHAR(255) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_bin`,
      record LONGTEXT NOT NULL,
      created_at DATETIME NOT NULL,
      last_used_at DATETIME DEFAULT NULL,
      revoked_at DATETIME DEFAULT NULL,
      UNIQUE INDEX uniq_restore_credential_id (credential_id),
      INDEX idx_restore_credential_user (user_id),
      PRIMARY KEY(id),
      CONSTRAINT FK_EBC186F7A76ED395 FOREIGN KEY (user_id) REFERENCES fos_user (id) ON DELETE CASCADE
    ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    $this->addSql('CREATE TABLE restore_credential_challenge (
      challenge VARCHAR(64) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_bin`,
      operation VARCHAR(16) NOT NULL,
      expires_at DATETIME NOT NULL,
      user_id CHAR(36) DEFAULT NULL,
      code_challenge VARCHAR(43) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_bin`,
      INDEX idx_restore_credential_challenge_expires (expires_at),
      INDEX IDX_CAE1732DA76ED395 (user_id),
      PRIMARY KEY(challenge),
      CONSTRAINT FK_CAE1732DA76ED395 FOREIGN KEY (user_id) REFERENCES fos_user (id) ON DELETE CASCADE
    ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE restore_credential_challenge');
    $this->addSql('DROP TABLE restore_credential');
  }
}
