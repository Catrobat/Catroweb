<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224120000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'Delete studio notifications with their studio or person; the deletion warning stays and gets its own studio column';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    // The rows already satisfy the old keys. Without a new check the table is not locked for writes.
    $this->addSql('SET FOREIGN_KEY_CHECKS = 0');
    $this->addSql('ALTER TABLE CatroNotification ADD COLUMN IF NOT EXISTS warned_studio_id CHAR(36) DEFAULT NULL, ADD INDEX IF NOT EXISTS IDX_22087FCA707020A2 (warned_studio_id), ADD CONSTRAINT FK_22087FCA707020A2 FOREIGN KEY IF NOT EXISTS (warned_studio_id) REFERENCES studio (id) ON DELETE SET NULL');
    $this->addSql("UPDATE CatroNotification SET warned_studio_id = studio_id, studio_id = NULL WHERE notification_type = 'studio_deletion_warning' AND studio_id IS NOT NULL");
    // One statement, so nothing can be deleted while a key is missing. MariaDB refuses to reuse a key's name in it.
    $this->addSql('ALTER TABLE CatroNotification
      DROP FOREIGN KEY IF EXISTS FK_notify_studio, DROP FOREIGN KEY IF EXISTS FK_notify_comment_user, DROP FOREIGN KEY IF EXISTS FK_notify_project_user,
      ADD CONSTRAINT FK_22087FCA446F285F FOREIGN KEY IF NOT EXISTS (studio_id) REFERENCES studio (id) ON DELETE CASCADE,
      ADD CONSTRAINT FK_22087FCA541DB185 FOREIGN KEY IF NOT EXISTS (comment_user_id) REFERENCES fos_user (id) ON DELETE CASCADE,
      ADD CONSTRAINT FK_22087FCA3170DFF0 FOREIGN KEY IF NOT EXISTS (project_user_id) REFERENCES fos_user (id) ON DELETE CASCADE');
    // Left behind by SET NULL. The admin of an answered join request is not named, so that one may be missing.
    $this->addSql("DELETE FROM CatroNotification WHERE (notification_type IN ('studio_comment', 'studio_project', 'studio_join_request') AND studio_id IS NULL)
      OR (notification_type = 'studio_comment' AND comment_user_id IS NULL)
      OR (notification_type = 'studio_project' AND project_user_id IS NULL)");
    $this->addSql('SET FOREIGN_KEY_CHECKS = 1');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE CatroNotification
      DROP FOREIGN KEY FK_22087FCA446F285F, DROP FOREIGN KEY FK_22087FCA541DB185, DROP FOREIGN KEY FK_22087FCA3170DFF0,
      ADD CONSTRAINT FK_notify_studio FOREIGN KEY (studio_id) REFERENCES studio (id) ON DELETE SET NULL,
      ADD CONSTRAINT FK_notify_comment_user FOREIGN KEY (comment_user_id) REFERENCES fos_user (id) ON DELETE SET NULL,
      ADD CONSTRAINT FK_notify_project_user FOREIGN KEY (project_user_id) REFERENCES fos_user (id) ON DELETE SET NULL');
    $this->addSql("UPDATE CatroNotification SET studio_id = warned_studio_id WHERE notification_type = 'studio_deletion_warning'");
    $this->addSql('ALTER TABLE CatroNotification DROP FOREIGN KEY FK_22087FCA707020A2');
    $this->addSql('ALTER TABLE CatroNotification DROP warned_studio_id');
  }
}
