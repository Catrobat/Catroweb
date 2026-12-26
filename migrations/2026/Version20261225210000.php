<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225210000 extends AbstractMigration
{
  private const array RENAMED_INDEXES = [
    'CatroNotification' => [
      'IDX_notify_studio' => 'IDX_22087FCA446F285F',
      'IDX_notify_comment_user' => 'IDX_22087FCA541DB185',
      'IDX_notify_project_user' => 'IDX_22087FCA3170DFF0',
    ],
    'email_daily_budget' => ['UNIQ_email_daily_budget_date' => 'UNIQ_A7DF2684AA9E377A'],
    'featured_banner' => [
      'IDX_featured_banner_program' => 'IDX_7F1E8B463EB8070A',
      'IDX_featured_banner_studio' => 'IDX_7F1E8B46446F285F',
    ],
    'featured_studio' => ['IDX_featured_studio_studio' => 'IDX_5AA83417446F285F'],
  ];

  #[\Override]
  public function getDescription(): string
  {
    return 'Bring the database in sync with the entities: drop three unused tables, old type comments, defaults and index names';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->abortIf(
      $schema->hasTable('ProgramInappropriateReport') && false !== $this->connection->fetchOne('SELECT 1 FROM ProgramInappropriateReport LIMIT 1'),
      'ProgramInappropriateReport still has rows. Save or delete them first, this migration drops the table.',
    );

    $this->limitLockWait();
    // Empty on production, and no code has used them since the user similarity and old report code was removed.
    $this->addSql('DROP TABLE IF EXISTS ProgramInappropriateReport');
    $this->addSql('DROP TABLE IF EXISTS user_like_similarity_relation');
    $this->addSql('DROP TABLE IF EXISTS user_remix_similarity_relation');

    $this->modifyColumns([
      'CatroNotification' => ['studio_id CHAR(36) DEFAULT NULL', 'created_at DATETIME NOT NULL'],
      'consent_log' => ['user_id CHAR(36) NOT NULL'],
      'featured_banner' => ['program_id CHAR(36) DEFAULT NULL', 'studio_id CHAR(36) DEFAULT NULL', 'active TINYINT(1) NOT NULL', 'priority INT NOT NULL'],
      'featured_studio' => ['studio_id CHAR(36) NOT NULL', 'priority INT NOT NULL'],
      'project_asset' => ['created_at DATETIME NOT NULL'],
      'project_asset_mapping' => ['project_id CHAR(36) NOT NULL'],
      'project_code_statistics' => ['program_id CHAR(36) NOT NULL'],
      'studio_join_requests' => ['created_at DATETIME NOT NULL'],
    ]);

    foreach (self::RENAMED_INDEXES as $table => $indexes) {
      $this->renameIndexes($table, $indexes);
    }
    $this->addSql('SET SESSION lock_wait_timeout = DEFAULT');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->limitLockWait();
    foreach (self::RENAMED_INDEXES as $table => $indexes) {
      $this->renameIndexes($table, array_flip($indexes));
    }

    $this->modifyColumns([
      'CatroNotification' => ["studio_id CHAR(36) DEFAULT NULL COMMENT '(DC2Type:guid)'", 'created_at DATETIME NOT NULL DEFAULT (UTC_TIMESTAMP())'],
      'consent_log' => ["user_id CHAR(36) NOT NULL COMMENT '(DC2Type:guid)'"],
      'featured_banner' => ["program_id CHAR(36) DEFAULT NULL COMMENT '(DC2Type:guid)'", "studio_id CHAR(36) DEFAULT NULL COMMENT '(DC2Type:guid)'", 'active TINYINT(1) NOT NULL DEFAULT 1', 'priority INT NOT NULL DEFAULT 0'],
      'featured_studio' => ["studio_id CHAR(36) NOT NULL COMMENT '(DC2Type:guid)'", 'priority INT NOT NULL DEFAULT 0'],
      'project_asset' => ["created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)'"],
      'project_asset_mapping' => ["project_id CHAR(36) NOT NULL COMMENT '(DC2Type:guid)'"],
      'project_code_statistics' => ["program_id CHAR(36) NOT NULL COMMENT '(DC2Type:guid)'"],
      'studio_join_requests' => ['created_at DATETIME NOT NULL DEFAULT (UTC_TIMESTAMP())'],
    ]);

    foreach (['user_like_similarity_relation' => ['FK_132DCA08B4E2BF69', 'FK_132DCA08B02C53F8'], 'user_remix_similarity_relation' => ['FK_143F09C7B4E2BF69', 'FK_143F09C7B02C53F8']] as $table => [$first, $second]) {
      $this->addSql(sprintf('CREATE TABLE IF NOT EXISTS %s (first_user_id CHAR(36) NOT NULL, second_user_id CHAR(36) NOT NULL, similarity NUMERIC(4, 3) DEFAULT 0.000 NOT NULL, created_at DATETIME NOT NULL, INDEX %s (first_user_id), INDEX %s (second_user_id), PRIMARY KEY (first_user_id, second_user_id), CONSTRAINT %s FOREIGN KEY (first_user_id) REFERENCES fos_user (id) ON DELETE CASCADE, CONSTRAINT %s FOREIGN KEY (second_user_id) REFERENCES fos_user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB', $table, str_replace('FK_', 'IDX_', $first), str_replace('FK_', 'IDX_', $second), $first, $second));
    }

    $this->addSql('CREATE TABLE IF NOT EXISTS ProgramInappropriateReport (id INT AUTO_INCREMENT NOT NULL, user_id CHAR(36) DEFAULT NULL, program_id CHAR(36) DEFAULT NULL, user_id_rep CHAR(36) DEFAULT NULL, note LONGTEXT NOT NULL, time DATETIME NOT NULL, state INT NOT NULL, projectVersion INT NOT NULL, category TEXT NOT NULL, INDEX IDX_ED2222483EB8070A (program_id), INDEX IDX_ED2222481B4D7895 (user_id_rep), INDEX IDX_ED222248A76ED395 (user_id), PRIMARY KEY (id), CONSTRAINT FK_ED2222481B4D7895 FOREIGN KEY (user_id_rep) REFERENCES fos_user (id) ON DELETE SET NULL, CONSTRAINT FK_ED2222483EB8070A FOREIGN KEY (program_id) REFERENCES program (id) ON DELETE SET NULL, CONSTRAINT FK_ED222248A76ED395 FOREIGN KEY (user_id) REFERENCES fos_user (id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    $this->addSql('SET SESSION lock_wait_timeout = DEFAULT');
  }

  /**
   * While an ALTER waits for a long transaction, every new query on that table waits behind it. Fail soon instead of
   * after a day (the default); up() can be started again.
   */
  private function limitLockWait(): void
  {
    $this->addSql('SET SESSION lock_wait_timeout = 10');
  }

  /**
   * @param array<string, string[]> $tables
   */
  private function modifyColumns(array $tables): void
  {
    foreach ($tables as $table => $columns) {
      // INSTANT: fail instead of copying a table, project_asset_mapping has more than a million rows.
      $this->addSql(sprintf('ALTER TABLE %s MODIFY %s, ALGORITHM=INSTANT', $table, implode(', MODIFY ', $columns)));
    }
  }

  /**
   * @param array<string, string> $indexes
   */
  private function renameIndexes(string $table, array $indexes): void
  {
    $renames = [];
    foreach ($indexes as $from => $to) {
      $renames[] = sprintf('RENAME INDEX IF EXISTS %s TO %s', $from, $to);
    }
    $this->addSql(sprintf('ALTER TABLE %s %s, ALGORITHM=INSTANT', $table, implode(', ', $renames)));
  }
}
