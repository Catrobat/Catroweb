<?php

declare(strict_types=1);

namespace App\System\Commands\Maintenance;

use App\Project\CatrobatFile\ProjectFileRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

#[AsCommand(name: 'catrobat:clean:compressed', description: 'Removes the compressed project data that can be rebuilt.')]
class CleanCompressedProjectsCommand extends Command
{
  private readonly string $compressed_path;

  private readonly string $extract_path;

  /**
   * @throws \Exception
   */
  public function __construct(ParameterBagInterface $parameter_bag, private readonly Connection $connection)
  {
    parent::__construct();
    /** @var string $compressed_path */
    $compressed_path = $parameter_bag->get('catrobat.file.storage.dir');
    $trimmed = rtrim($compressed_path, '/\\');
    if ('' === $trimmed) {
      throw new \Exception('Invalid compressed project storage path given');
    }

    $this->compressed_path = $trimmed.DIRECTORY_SEPARATOR;
    /** @var string $extract_path */
    $extract_path = $parameter_bag->get('catrobat.file.extract.dir');
    $this->extract_path = rtrim($extract_path, '/\\').DIRECTORY_SEPARATOR;
  }

  /**
   * @throws \Exception
   */
  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    if (!is_dir($this->compressed_path)) {
      return Command::SUCCESS;
    }

    $files = glob($this->compressed_path.'*'); // get all file names
    if (false === $files) {
      return Command::SUCCESS;
    }

    $project_ids = array_fill_keys(array_map(strval(...), $this->connection->fetchFirstColumn('SELECT id FROM program')), true);
    $kept = 0;
    foreach ($files as $file) {
      if (!is_file($file) && !is_link($file)) {
        continue;
      }

      // An upload that is still running. What an interrupted one left behind goes with a later run.
      if (str_ends_with($file, ProjectFileRepository::STAGED_SUFFIX) && @filectime($file) > time() - 86_400) {
        continue;
      }

      // Also matches the backup of the old zip that uploads made in earlier versions.
      $project_id = preg_replace('/\.catrobat(\.bak)?$/', '', basename($file)) ?? '';
      if (isset($project_ids[$project_id]) && !$this->canBeRebuilt($project_id)) {
        ++$kept;
        continue;
      }

      @unlink($file);
    }

    if ($kept > 0) {
      $output->writeln(sprintf('Kept %d files: their projects have no extracted files to rebuild them from.', $kept));
    }

    return Command::SUCCESS;
  }

  private function canBeRebuilt(string $project_id): bool
  {
    $code_xml = $this->extract_path.$project_id.'/code.xml';

    // An empty code.xml is as good as none.
    return is_file($code_xml) && filesize($code_xml) > 0;
  }
}
