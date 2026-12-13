<?php

declare(strict_types=1);

namespace App\System\Commands\Maintenance;

use App\DB\Entity\Project\Project;
use App\Storage\ScreenshotRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * HiddenProjectImagesListener moves the images as soon as a project is hidden or restored. This command does the same for
 * what the listener can't see: projects that were hidden before it existed, raw SQL changes, and moves that failed.
 */
#[AsCommand(
  name: 'catrobat:sync:hidden-project-images',
  description: 'Take the images of hidden projects off the web, and put those of visible projects back.',
)]
class SyncHiddenProjectImagesCommand extends Command
{
  private const int BATCH_SIZE = 500;

  public function __construct(
    private readonly EntityManagerInterface $entity_manager,
    private readonly ScreenshotRepository $screenshot_repository,
    private readonly LoggerInterface $logger,
  ) {
    parent::__construct();
  }

  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $conn = $this->entity_manager->getConnection();
    $table = $this->entity_manager->getClassMetadata(Project::class)->getTableName();
    $taken_off = 0;
    $put_back = 0;
    $failed = 0;

    $last_id = '';
    while ([] !== ($rows = $conn->fetchAllKeyValue(
      sprintf('SELECT id, visible = 0 OR auto_hidden = 1 FROM %s WHERE id > :last ORDER BY id LIMIT %d', $table, self::BATCH_SIZE),
      ['last' => $last_id],
    ))) {
      foreach ($rows as $id => $is_hidden) {
        $id = (string) $id; // a numeric id (test fixtures) becomes an int array key
        $last_id = $id;

        try {
          if ($is_hidden) {
            $taken_off += (int) $this->screenshot_repository->hide($id);
          } elseif ($this->screenshot_repository->isHidden($id) && $this->isStillVisible($id, $table)) {
            $this->screenshot_repository->show($id);
            ++$put_back;
          }
        } catch (\Throwable $e) {
          ++$failed;
          $io->warning(sprintf('Moving the images of project %s failed: %s', $id, $e->getMessage()));
          $this->logger->error('Could not move the images of project {id}: {error}', ['id' => $id, 'error' => $e->getMessage()]);
        }
      }
    }

    $io->writeln(sprintf('Images of hidden projects taken off the web: %d, of visible projects put back: %d, failed: %d.', $taken_off, $put_back, $failed));

    // Also after a failed move: cron would repeat a failed run, and so the walk over all projects, every five minutes.
    return Command::SUCCESS;
  }

  /** Asks again before anything becomes public: the project may have been hidden since its batch was read. */
  private function isStillVisible(string $id, string $table): bool
  {
    return false !== $this->entity_manager->getConnection()->fetchOne(
      sprintf('SELECT 1 FROM %s WHERE id = :id AND visible = 1 AND auto_hidden = 0', $table),
      ['id' => $id],
    );
  }
}
