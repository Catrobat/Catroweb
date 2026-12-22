<?php

declare(strict_types=1);

namespace App\System\Commands\Maintenance;

use App\DB\Entity\Project\Project;
use App\Project\CatrobatFile\CatrobatFileExtractor;
use App\Project\CatrobatFile\CatrobatFileSanitizer;
use App\Project\ProjectDeduplicationService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;

/**
 * One-off: the sanitizer used to delete the folder of every scene whose name has a special character (the folder holds
 * the encoded name, "Level 1%3A Start"), with all its images and sounds. The uploaded zip still has them until
 * catrobat:clean:compressed removes it, so run this before. It extracts the zip again, sanitizes it and replaces the
 * extracted files and asset mappings; nothing else of the project changes. What the cleanup already deleted is gone.
 */
#[AsCommand(
  name: 'catrobat:projects:repair-scene-files',
  description: 'Restore the files of scenes with special characters in their name from the uploaded zip, if it still exists',
)]
class RepairSceneFilesCommand extends Command
{
  private readonly string $zip_dir;

  private readonly string $extract_dir;

  public function __construct(
    private readonly Connection $connection,
    private readonly EntityManagerInterface $entity_manager,
    private readonly CatrobatFileExtractor $file_extractor,
    private readonly CatrobatFileSanitizer $file_sanitizer,
    private readonly ProjectDeduplicationService $deduplication_service,
    #[Autowire('%catrobat.file.storage.dir%')]
    string $zip_dir,
    #[Autowire('%catrobat.file.extract.dir%')]
    string $extract_dir,
  ) {
    parent::__construct();
    $this->zip_dir = rtrim($zip_dir, '/\\').DIRECTORY_SEPARATOR;
    $this->extract_dir = rtrim($extract_dir, '/\\').DIRECTORY_SEPARATOR;
  }

  #[\Override]
  protected function configure(): void
  {
    $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the projects that would be repaired');
  }

  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $dry_run = true === $input->getOption('dry-run');

    $repaired = 0;
    $failed = 0;
    foreach ($this->connection->fetchFirstColumn('SELECT id FROM program') as $project_id) {
      $project_id = (string) $project_id;
      if (!$this->needsRepair($project_id)) {
        continue;
      }

      if ($dry_run) {
        ++$repaired;
        $io->writeln($project_id.': would repair');
        continue;
      }

      try {
        $this->repair($project_id);
        ++$repaired;
        $io->writeln($project_id.': repaired');
      } catch (\Throwable $throwable) {
        ++$failed;
        $io->warning($project_id.': '.$throwable->getMessage());
      }
    }

    $summary = sprintf('%s %d project(s), %d failed.', $dry_run ? 'Would repair' : 'Repaired', $repaired, $failed);
    if ($failed > 0) {
      $io->warning($summary);

      return Command::FAILURE;
    }

    $io->success($summary);

    return Command::SUCCESS;
  }

  /**
   * The zip has a scene folder with an encoded name that the extracted files lack.
   */
  private function needsRepair(string $project_id): bool
  {
    $zip_path = $this->zip_dir.$project_id.'.catrobat';
    if (!is_file($zip_path) || !is_dir($this->extract_dir.$project_id)) {
      return false;
    }

    $zip = new \ZipArchive();
    if (true !== $zip->open($zip_path)) {
      return false;
    }

    try {
      for ($i = 0; $i < $zip->numFiles; ++$i) {
        $parts = explode('/', (string) $zip->getNameIndex($i));
        if (count($parts) > 1 && str_contains($parts[0], '%') && !is_dir($this->extract_dir.$project_id.DIRECTORY_SEPARATOR.$parts[0])) {
          return true;
        }
      }
    } finally {
      $zip->close();
    }

    return false;
  }

  private function repair(string $project_id): void
  {
    $project = $this->entity_manager->find(Project::class, $project_id) ?? throw new \RuntimeException('Project not found');

    $extracted_file = $this->file_extractor->extract(new File($this->zip_dir.$project_id.'.catrobat'));
    $filesystem = new Filesystem();
    try {
      $this->file_sanitizer->sanitize($extracted_file);

      // One transaction, so a failure keeps the old mappings: without them the zip cannot be rebuilt.
      $this->connection->transactional(function () use ($project_id, $project, $extracted_file): void {
        $this->deduplication_service->removeProjectMappings($project_id);
        $this->deduplication_service->deduplicateProject($project, $extracted_file->getPath());
      });

      $target = $this->extract_dir.$project_id;
      $filesystem->remove($target);
      $filesystem->rename($extracted_file->getPath(), $target);
    } finally {
      $filesystem->remove($extracted_file->getPath());
      $this->entity_manager->clear();
    }
  }
}
