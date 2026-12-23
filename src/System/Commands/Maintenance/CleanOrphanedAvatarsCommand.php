<?php

declare(strict_types=1);

namespace App\System\Commands\Maintenance;

use App\DB\Entity\User\User;
use App\Storage\Images\ImageVariantLayout;
use App\User\UserAvatarService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes the avatar files no user points to any more: those of accounts deleted before
 * {@see \App\User\EntityListener\UserAvatarRemovalListener} removed them with the account, and files whose deletion
 * failed. Meant to be run once after the deployment, and again whenever the deletion logged an error.
 */
#[AsCommand(
  name: 'catrobat:clean:orphaned-avatars',
  description: 'Delete avatar files that belong to no user (e.g. of deleted accounts)',
)]
class CleanOrphanedAvatarsCommand extends Command
{
  /** An upload writes its files before the flush that saves their key: leave a fresh file a day to be claimed. */
  public const string GRACE_PERIOD = '-1 day';

  private const int KEY_CHUNK_SIZE = 500;

  public function __construct(
    private readonly EntityManagerInterface $entity_manager,
    private readonly UserAvatarService $user_avatar_service,
    private readonly LoggerInterface $cleanupLogger,
  ) {
    parent::__construct();
  }

  #[\Override]
  protected function configure(): void
  {
    $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count what would be deleted');
  }

  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $dry_run = $input->getOption('dry-run');

    $orphans = $this->findOrphanedKeys();
    $deleted = 0;
    $failed = 0;
    foreach ($orphans as $key) {
      if ($dry_run) {
        ++$deleted;
        continue;
      }

      try {
        $this->user_avatar_service->removeFiles($key);
        ++$deleted;
      } catch (\Throwable $e) {
        ++$failed;
        $this->cleanupLogger->warning('cleanup_skipped', ['rule' => 'orphaned_avatars', 'avatar_key' => $key, 'error' => $e->getMessage()]);
      }
    }

    if ($dry_run) {
      $io->success("Dry run: the files of {$deleted} orphaned avatars would be deleted.");

      return Command::SUCCESS;
    }

    $this->cleanupLogger->info('cleanup_run', ['rule' => 'orphaned_avatars', 'deleted' => $deleted, 'failed' => $failed]);
    $io->success("Deleted the files of {$deleted} orphaned avatars, {$failed} could not be deleted.");

    return Command::SUCCESS;
  }

  /**
   * @return list<string> the avatar keys that have files older than the grace period and no user
   */
  private function findOrphanedKeys(): array
  {
    $directory = rtrim($this->user_avatar_service->getStorageDir(), '/');
    if (!is_dir($directory)) {
      return [];
    }

    $pattern = '/^(?<key>.+)-(?:'.implode('|', ImageVariantLayout::variants()).')@\d+x\.(?:'.implode('|', ImageVariantLayout::formats()).')$/';
    $threshold = new \DateTime(self::GRACE_PERIOD)->getTimestamp();

    // A key stays unless all of its files are old enough: one fresh file means an upload may still be claiming it.
    /** @var array<string, bool> $candidates */
    $candidates = [];
    foreach (new \DirectoryIterator($directory) as $file) {
      if (!$file->isFile() || 1 !== preg_match($pattern, $file->getFilename(), $matches)) {
        continue;
      }

      $key = $matches['key'];
      $old = $file->getMTime() < $threshold;
      $candidates[$key] = ($candidates[$key] ?? true) && $old;
    }

    $keys = array_map(strval(...), array_keys(array_filter($candidates)));
    $orphans = [];
    foreach (array_chunk($keys, self::KEY_CHUNK_SIZE) as $chunk) {
      $in_use = $this->entity_manager->createQueryBuilder()
        ->select('u.avatar_key')
        ->from(User::class, 'u')
        ->where('u.avatar_key IN (:keys)')
        ->setParameter('keys', $chunk)
        ->getQuery()
        ->getSingleColumnResult()
      ;
      array_push($orphans, ...array_diff($chunk, array_map(strval(...), $in_use)));
    }

    return $orphans;
  }
}
