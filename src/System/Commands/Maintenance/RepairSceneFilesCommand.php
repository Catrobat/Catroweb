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
 * extracted files and asset mappings; nothing else of the project changes (the project keeps its extracted code.xml: the
 * one in the zip lacks what the upload changed, such as cleaned texts, the licence and remix links). A project whose zip
 * changes meanwhile is skipped, its new upload has the files. What the cleanup already deleted is gone.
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
    $skipped = 0;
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
      } catch (ProjectZipChangedException) {
        ++$skipped;
        $io->writeln($project_id.': skipped, its zip changed meanwhile');
      } catch (\Throwable $throwable) {
        ++$failed;
        $io->warning($project_id.': '.$throwable->getMessage());
      }
    }

    $summary = sprintf('%s %d project(s), %d skipped, %d failed.', $dry_run ? 'Would repair' : 'Repaired', $repaired, $skipped, $failed);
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
      foreach ($this->sceneFolders($zip) as $folder) {
        if (str_contains($folder, '%') && !is_dir($this->extract_dir.$project_id.DIRECTORY_SEPARATOR.$folder)) {
          return true;
        }
      }
    } finally {
      $zip->close();
    }

    return false;
  }

  /**
   * The folders in the project's root, as CatrobatFileExtractor finds them: some apps wrap all files in one folder,
   * which then is the root.
   *
   * @return list<string>
   */
  private function sceneFolders(\ZipArchive $zip): array
  {
    $names = [];
    for ($i = 0; $i < $zip->numFiles; ++$i) {
      $names[] = (string) $zip->getNameIndex($i);
    }

    $top_level = array_unique(array_map(static fn (string $name): string => explode('/', $name)[0], $names));
    $prefix = '';
    if (!in_array('code.xml', $names, true) && 1 === count($top_level) && in_array($top_level[array_key_first($top_level)].'/code.xml', $names, true)) {
      $prefix = $top_level[array_key_first($top_level)].'/';
    }

    $folders = [];
    foreach ($names as $name) {
      if ('' === $prefix || str_starts_with($name, $prefix)) {
        $parts = explode('/', substr($name, strlen($prefix)));
        if (count($parts) > 1) {
          $folders[$parts[0]] = true;
        }
      }
    }

    return array_map(strval(...), array_keys($folders));
  }

  /**
   * @throws ProjectZipChangedException
   */
  private function repair(string $project_id): void
  {
    $project = $this->entity_manager->find(Project::class, $project_id) ?? throw new \RuntimeException('Project not found');
    $zip_path = $this->zip_dir.$project_id.'.catrobat';
    $target = $this->extract_dir.$project_id;
    $zip_signature = $this->signature($zip_path);

    $extracted_file = $this->file_extractor->extract(new File($zip_path));
    $filesystem = new Filesystem();
    $aside = $target.'.old-'.bin2hex(random_bytes(4));
    try {
      $this->file_sanitizer->sanitize($extracted_file);

      // The zip's code.xml is the upload as it came: the project's own has what the upload changed.
      if (!is_file($target.'/code.xml')) {
        throw new \RuntimeException('The extracted files have no code.xml');
      }
      $filesystem->copy($target.'/code.xml', $extracted_file->getPath().'code.xml', true);

      // One transaction, so a failure keeps the old mappings: without them the zip cannot be rebuilt.
      $this->connection->transactional(function () use ($project_id, $project, $extracted_file, $zip_path, $zip_signature): void {
        $this->deduplication_service->removeProjectMappings($project_id);
        $this->deduplication_service->deduplicateProject($project, $extracted_file->getPath());
        // A new upload replaces the zip, then the mappings and the files: its own are right, so keep them.
        if ($this->signature($zip_path) !== $zip_signature) {
          throw new ProjectZipChangedException();
        }
      });

      // The old files stay until the new ones are in place.
      $filesystem->rename($target, $aside);
      try {
        $filesystem->rename($extracted_file->getPath(), $target);
      } catch (\Throwable $throwable) {
        $filesystem->rename($aside, $target);
        throw $throwable;
      }
    } finally {
      $filesystem->remove([$extracted_file->getPath(), $aside]);
      $this->entity_manager->clear();
    }
  }

  /**
   * @return list<int>|null null when there is no zip
   */
  private function signature(string $zip_path): ?array
  {
    clearstatcache(true, $zip_path);
    $stat = @stat($zip_path);

    return false === $stat ? null : [$stat['mtime'], $stat['size'], $stat['ino']];
  }
}
