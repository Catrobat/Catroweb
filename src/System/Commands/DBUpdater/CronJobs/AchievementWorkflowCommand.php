<?php

declare(strict_types=1);

namespace App\System\Commands\DBUpdater\CronJobs;

use App\DB\Entity\User\Achievements\Achievement;
use App\DB\Entity\User\Achievements\UserAchievement;
use App\DB\Entity\User\User;
use App\User\Achievements\AchievementManager;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'catrobat:workflow:achievement', description: 'Unlock bronze_user, silver_user, gold_user, diamond_user or perfect_profile achievements')]
class AchievementWorkflowCommand extends Command
{
  public function __construct(private readonly UserManager $user_manager, private readonly AchievementManager $achievement_manager, private readonly EntityManagerInterface $entity_manager)
  {
    parent::__construct();
  }

  #[\Override]
  protected function configure(): void
  {
    $this->addArgument('achievement', InputArgument::REQUIRED, 'The internal title of the achievement to unlock');
  }

  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $achievement = $input->getArgument('achievement');
    $unlock = match ($achievement) {
      Achievement::BRONZE_USER => $this->achievement_manager->unlockAchievementBronzeUser(...),
      Achievement::SILVER_USER => $this->achievement_manager->unlockAchievementSilverUser(...),
      Achievement::GOLD_USER => $this->achievement_manager->unlockAchievementGoldUser(...),
      Achievement::DIAMOND_USER => $this->achievement_manager->unlockAchievementDiamondUser(...),
      Achievement::PERFECT_PROFILE => $this->achievement_manager->unlockAchievementPerfectProfile(...),
      default => null,
    };
    if (null === $unlock) {
      $output->writeln('<error>Expected bronze_user, silver_user, gold_user, diamond_user or perfect_profile.</error>');

      return Command::INVALID;
    }

    $years = match ($achievement) {
      Achievement::SILVER_USER => 1,
      Achievement::GOLD_USER => 4,
      Achievement::DIAMOND_USER => 7,
      default => null,
    };
    $awarded = $this->achievement_manager->findUserAchievementsOfAchievement($achievement);
    $excluded_ids = array_map(static fn (UserAchievement $award): ?string => $award->getUser()->getId(), $awarded);
    $candidate_ids = null === $years ? $this->user_manager->getUserIDList() : $this->user_manager->getActiveUserIDList($years);
    $had_failures = false;

    foreach (array_diff($candidate_ids, $excluded_ids) as $id) {
      $user = $this->user_manager->find($id);
      if (!$user instanceof User) {
        continue;
      }

      try {
        $unlock($user);
      } catch (\Exception $exception) {
        $had_failures = true;
        $output->writeln('<error>'.$exception->getMessage().'</error>');
        if (!$this->entity_manager->isOpen()) {
          return Command::FAILURE;
        }
      }
    }

    return $had_failures ? Command::FAILURE : Command::SUCCESS;
  }
}
