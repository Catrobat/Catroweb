<?php

declare(strict_types=1);

namespace App\System\Commands\Maintenance;

use App\Api\Services\User\UserRequestValidator;
use App\DB\Entity\User\ConsentLog;
use App\DB\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * is_minor and consent_status are set from the date of birth when the account is registered. This command ends the
 * restrictions on the birthday they stop applying:
 *
 * - From PARENTAL_CONSENT_AGE the user no longer needs a parent's consent. Whatever the status is (pending, granted or
 *   revoked), it becomes not_required, and the parent e-mail is removed, so the parent portal no longer lists the
 *   account and a signed link can no longer act on it. A revocation ends with the consent requirement: the user is old
 *   enough to decide alone. Every change is kept in the consent log.
 * - From MINOR_AGE the user is no longer flagged as a minor.
 */
#[AsCommand(
  name: 'catrobat:update:age-restrictions',
  description: 'End the minor flag and the parental consent of users who have reached the respective age',
)]
class UpdateAgeRestrictionsCommand extends Command
{
  public const string LOG_ACTION = 'consent_expired';

  private const int BATCH_SIZE = 100;

  public function __construct(private readonly EntityManagerInterface $entity_manager)
  {
    parent::__construct();
  }

  #[\Override]
  protected function configure(): void
  {
    $this->addOption(
      'dry-run',
      null,
      InputOption::VALUE_NONE,
      'Show how many users would be changed without changing them',
    );
  }

  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $dry_run = $input->getOption('dry-run');
    $today = new \DateTimeImmutable('today');

    $consent_query = $this->usersBornOnOrBefore(self::birthdayCutoff($today, UserRequestValidator::PARENTAL_CONSENT_AGE))
      ->andWhere("u.consent_status <> 'not_required' OR u.parent_email IS NOT NULL")
    ;
    $minor_query = $this->usersBornOnOrBefore(self::birthdayCutoff($today, UserRequestValidator::MINOR_AGE))
      ->andWhere('u.is_minor = :minor')
      ->setParameter('minor', true)
    ;

    if ($dry_run) {
      $io->note(sprintf(
        'Dry run: would end the parental consent of %d user(s) and the minor flag of %d user(s).',
        $this->count($consent_query),
        $this->count($minor_query),
      ));

      return Command::SUCCESS;
    }

    $consent_ended = $this->process($consent_query, $this->endConsent(...));
    $minor_ended = $this->process($minor_query, static function (User $user): void {
      $user->setMinor(false);
    });

    $io->success(sprintf('Ended the parental consent of %d user(s) and the minor flag of %d user(s).', $consent_ended, $minor_ended));

    return Command::SUCCESS;
  }

  /**
   * The latest date of birth that has reached the age today: a Feb 29 in a year without one is Feb 28, the same as
   * DateTime::diff() counts the birthday of a user born on Feb 29.
   */
  private static function birthdayCutoff(\DateTimeImmutable $today, int $age): \DateTimeImmutable
  {
    $year = (int) $today->format('Y') - $age;
    $month = (int) $today->format('n');
    $day = (int) $today->format('j');
    if (!checkdate($month, $day, $year)) {
      $day = 28;
    }

    return $today->setDate($year, $month, $day);
  }

  private function usersBornOnOrBefore(\DateTimeImmutable $cutoff): QueryBuilder
  {
    return $this->entity_manager->createQueryBuilder()
      ->select('u')
      ->from(User::class, 'u')
      ->where('u.date_of_birth IS NOT NULL')
      ->andWhere('u.date_of_birth <= :cutoff')
      ->setParameter('cutoff', $cutoff, 'date_immutable')
    ;
  }

  private function count(QueryBuilder $query): int
  {
    return (int) (clone $query)->select('COUNT(u.id)')->getQuery()->getSingleScalarResult();
  }

  /**
   * Changed users no longer match the query, so asking for the first batch again ends once none is left.
   *
   * @param callable(User): void $change
   */
  private function process(QueryBuilder $query, callable $change): int
  {
    $processed = 0;

    while (true) {
      $users = (clone $query)->setMaxResults(self::BATCH_SIZE)->getQuery()->getResult();
      if ([] === $users) {
        return $processed;
      }

      foreach ($users as $user) {
        $change($user);
        ++$processed;
      }

      $this->entity_manager->flush();
      $this->entity_manager->clear();
    }
  }

  private function endConsent(User $user): void
  {
    $parent_email = $user->getParentEmail();

    $user->setConsentStatus('not_required');
    $user->setParentEmail(null);

    $this->entity_manager->persist(new ConsentLog($user, self::LOG_ACTION, $parent_email ?? ''));
  }
}
