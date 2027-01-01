<?php

declare(strict_types=1);

namespace App\System\Commands\Reset;

use App\Storage\FileHelper;
use App\System\Commands\Helpers\CommandHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

#[AsCommand(name: 'catrobat:purge', description: 'Purge all database and file data')]
class PurgeCommand extends Command
{
  public function __construct(
    private readonly ParameterBagInterface $parameter_bag,
    private readonly EntityManagerInterface $entity_manager,
  ) {
    parent::__construct();
  }

  #[\Override]
  protected function configure(): void
  {
    $this
      ->addOption('force', 'f', InputOption::VALUE_NONE)
    ;
  }

  /**
   * @throws \Exception
   */
  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    if (!$input->getOption('force')) {
      $output->writeln("This command will delete everything, use with caution! Use '--force' option if you are sure.");

      return 1;
    }

    $output->writeln('Deleting all catrobat data');

    $progress = new ProgressBar($output, 10);
    $progress->start();

    $progress->setMessage('Deleting Screenshots');
    /** @var string $dir */
    $dir = $this->parameter_bag->get('catrobat.screenshot.dir');
    FileHelper::emptyDirectory($dir);
    $progress->advance();

    $progress->setMessage('Deleting Thumbnails');
    /** @var string $dir */
    $dir = $this->parameter_bag->get('catrobat.thumbnail.dir');
    FileHelper::emptyDirectory($dir);
    $progress->advance();

    $progress->setMessage('Deleting Images Of Hidden Projects');
    /** @var string $dir */
    $dir = $this->parameter_bag->get('catrobat.hidden_images.dir');
    FileHelper::emptyDirectory($dir);
    $progress->advance();

    $progress->setMessage('Deleting Catrobat Files');
    /** @var string $dir */
    $dir = $this->parameter_bag->get('catrobat.file.storage.dir');
    FileHelper::emptyDirectory($dir);
    $progress->advance();

    $progress->setMessage('Deleting Extracted Catrobat Files');
    /** @var string $dir */
    $dir = $this->parameter_bag->get('catrobat.file.extract.dir');
    FileHelper::emptyDirectory($dir);
    $progress->advance();

    $progress->setMessage('Deleting Featured Images');
    /** @var string $dir */
    $dir = $this->parameter_bag->get('catrobat.featuredimage.dir');
    FileHelper::emptyDirectory($dir);
    $progress->advance();

    $progress->setMessage('Deleting Media Assets');
    /** @var string $dir */
    $dir = $this->parameter_bag->get('catrobat.media.path');
    FileHelper::emptyDirectory($dir);
    $progress->advance();

    $progress->setMessage('Deleting Templates');
    /** @var string $dir */
    $dir = $this->parameter_bag->get('catrobat.template.dir');
    FileHelper::emptyDirectory($dir);
    $progress->advance();

    $progress->setMessage('Dropping all tables');
    $this->dropAllTables($output);
    $progress->advance();
    $progress->advance();

    $progress->setMessage('(Re-) Creating Database; executing migrations');
    CommandHelper::executeShellCommand(
      ['bin/console', 'doctrine:migrations:migrate', '--no-interaction'], ['timeout' => 320],
      'Execute the migration to the latest version', $output
    );

    $progress->advance();
    $progress->finish();

    $output->writeln('');

    return 0;
  }

  private function dropAllTables(OutputInterface $output): void
  {
    $connection = $this->entity_manager->getConnection();
    $schema_manager = $connection->createSchemaManager();
    $tables = $schema_manager->listTableNames();

    if ([] === $tables) {
      $output->writeln('No tables to drop.');

      return;
    }

    $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $table) {
      $connection->executeStatement('DROP TABLE IF EXISTS '.$connection->quoteIdentifier($table));
    }
    $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

    $output->writeln(sprintf('Dropped %d tables.', count($tables)));
  }
}
