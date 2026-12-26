<?php

declare(strict_types=1);

namespace App\System\Commands\Maintenance;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
  name: 'catrobat:clean:unverified-users',
  description: 'Delete user accounts that have not been verified within the retention period',
)]
class CleanUnverifiedUsersCommand extends Command
{
  private const int DEFAULT_RETENTION_DAYS = 30;

  public function __construct(
    private readonly EntityManagerInterface $entity_manager,
    private readonly UserManager $user_manager,
  ) {
    parent::__construct();
  }

  #[\Override]
  protected function configure(): void
  {
    $this->addOption(
      'days',
      'd',
      InputOption::VALUE_REQUIRED,
      'Number of days after which unverified accounts are deleted',
      (string) self::DEFAULT_RETENTION_DAYS,
    );
    $this->addOption(
      'dry-run',
      null,
      InputOption::VALUE_NONE,
      'Show which users would be deleted without actually deleting them',
    );
  }

  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $days = filter_var($input->getOption('days'), FILTER_VALIDATE_INT);
    if (false === $days || $days < 1) {
      $io->error('Days must be a positive integer.');

      return Command::INVALID;
    }

    $dryRun = $input->getOption('dry-run');

    $cutoff = new \DateTimeImmutable("-{$days} days");

    // Only registrations nobody completed. A new email address makes an old account unverified too: it gets the days
    // from that change or its last verification mail, and it stays if there is anything in it, which only a verified user can add.
    // A suspended or disabled account stays too, so the decision about it holds.
    $qb = $this->entity_manager->createQueryBuilder()
      ->select('u')
      ->from(User::class, 'u')
      ->where('u.verified = :verified')
      ->andWhere('u.profile_hidden = false')
      ->andWhere('u.enabled = true')
      ->andWhere('u.createdAt < :cutoff')
      ->andWhere('u.unverified_since IS NULL OR u.unverified_since < :cutoff_utc')
      ->andWhere('u.verification_requested_at IS NULL OR u.verification_requested_at < :cutoff')
      ->andWhere('NOT EXISTS (SELECT 1 FROM '.Project::class.' p WHERE p.user = u)')
      ->andWhere('NOT EXISTS (SELECT 1 FROM '.UserComment::class.' c WHERE c.user = u)')
      ->andWhere('NOT EXISTS (SELECT 1 FROM '.StudioUser::class.' s WHERE s.user = u)')
      ->setParameter('verified', false)
      ->setParameter('cutoff', $cutoff)
      ->setParameter('cutoff_utc', \DateTime::createFromImmutable($cutoff), 'utc_datetime') // unverified_since is stored in UTC
    ;

    $count = (int) (clone $qb)->select('COUNT(u.id)')->getQuery()->getSingleScalarResult();

    if (0 === $count) {
      $io->success('No unverified accounts older than '.$days.' days found.');

      return Command::SUCCESS;
    }

    if ($dryRun) {
      $io->note("Dry run: would delete {$count} unverified account(s).");

      return Command::SUCCESS;
    }

    $deleted = 0;
    $batchSize = 50;

    while ($deleted < $count) {
      $users = $qb->setMaxResults($batchSize)->getQuery()->getResult();
      if ([] === $users) {
        break;
      }

      foreach ($users as $user) {
        $this->user_manager->delete($user, false);
        ++$deleted;
      }

      $this->entity_manager->flush();
      $this->entity_manager->clear();
      $io->writeln(sprintf('  ... %d / %d deleted', $deleted, $count));
    }

    $io->success("Deleted {$deleted} unverified account(s) older than {$days} days.");

    return Command::SUCCESS;
  }
}
