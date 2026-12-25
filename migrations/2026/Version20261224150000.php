<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Recreate the fos_user foreign keys on the deprecated user similarity tables with ON DELETE CASCADE
 * so user deletion still succeeds after removing the User ORM collections.
 */
final class Version20261224150000 extends AbstractMigration
{
  private const array FOREIGN_KEYS = [
    'user_like_similarity_relation' => [
      'first_user_id' => 'FK_132DCA08B4E2BF69',
      'second_user_id' => 'FK_132DCA08B02C53F8',
    ],
    'user_remix_similarity_relation' => [
      'first_user_id' => 'FK_143F09C7B4E2BF69',
      'second_user_id' => 'FK_143F09C7B02C53F8',
    ],
  ];

  #[\Override]
  public function getDescription(): string
  {
    return 'Cascade fos_user deletions to user similarity tables after removing User ORM collections';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->recreateForeignKeys(' ON DELETE CASCADE');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->recreateForeignKeys();
  }

  private function recreateForeignKeys(string $on_delete = ''): void
  {
    // The rows already satisfy the existing keys. Without a new check the tables are not locked for writes.
    $this->addSql('SET FOREIGN_KEY_CHECKS = 0');
    foreach (self::FOREIGN_KEYS as $table => $columns) {
      $drops = [];
      $adds = [];
      foreach ($columns as $column => $constraint) {
        $drops[] = sprintf('DROP FOREIGN KEY IF EXISTS %s', $constraint);
        $adds[] = sprintf(
          'ADD CONSTRAINT %s FOREIGN KEY IF NOT EXISTS (%s) REFERENCES fos_user (id)%s',
          $constraint,
          $column,
          $on_delete,
        );
      }
      // Drop and re-add in separate statements because MariaDB refuses to reuse a constraint name in one ALTER TABLE.
      $this->addSql(sprintf('ALTER TABLE %s %s', $table, implode(', ', $drops)));
      $this->addSql(sprintf('ALTER TABLE %s %s', $table, implode(', ', $adds)));
    }
    $this->addSql('SET FOREIGN_KEY_CHECKS = 1');
  }
}
