<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226100000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'A project that was featured or used as an example, and a user who approved a project, can be deleted (#8456)';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->limitLockWait();
    $this->replaceForeignKey('featured', 'FK_3C1359D43EB8070A', 'program_id', 'program', 'ON DELETE SET NULL');
    $this->replaceForeignKey('example', 'FK_6EEC9B9F3EB8070A', 'program_id', 'program', 'ON DELETE SET NULL');
    $this->replaceForeignKey('program', 'FK_92ED77849D8F32D0', 'approved_by_user', 'fos_user', 'ON DELETE SET NULL');
    $this->addSql('SET SESSION lock_wait_timeout = DEFAULT');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->limitLockWait();
    $this->replaceForeignKey('featured', 'FK_3C1359D43EB8070A', 'program_id', 'program', '');
    $this->replaceForeignKey('example', 'FK_6EEC9B9F3EB8070A', 'program_id', 'program', '');
    $this->replaceForeignKey('program', 'FK_92ED77849D8F32D0', 'approved_by_user', 'fos_user', '');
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

  private function replaceForeignKey(string $table, string $name, string $column, string $referenced_table, string $on_delete): void
  {
    $this->addSql(sprintf('ALTER TABLE %s DROP FOREIGN KEY IF EXISTS %s', $table, $name));
    $this->addSql(trim(sprintf('ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (id) %s', $table, $name, $column, $referenced_table, $on_delete)));
  }
}
