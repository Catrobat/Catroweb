<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User\Notification;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\Notifications\NewProjectNotification;
use App\DB\Entity\User\User;
use App\User\Notification\NotifyFollowersOfNewProject;
use App\User\Notification\NotifyFollowersOfNewProjectHandler;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(NotifyFollowersOfNewProjectHandler::class)]
final class NotifyFollowersOfNewProjectHandlerTest extends KernelTestCase
{
  #[DataProvider('projectStates')]
  public function testNotifiesFollowersOnlyOfVisibleProjects(bool $visible, bool $auto_hidden, bool $debug_build, int $expected): void
  {
    $entity_manager = $this->getEntityManager();
    $entity_manager->getConnection()->beginTransaction();

    try {
      $project_id = $this->createProjectWithFollowers($entity_manager, 2, $visible, $auto_hidden, $debug_build);

      ($this->createHandler($entity_manager))(new NotifyFollowersOfNewProject($project_id));

      $this->assertSame($expected, $this->countNotifications($entity_manager, $project_id));
    } finally {
      $entity_manager->getConnection()->rollBack();
      $entity_manager->clear();
    }
  }

  /**
   * @return array<string, array{bool, bool, bool, int}>
   */
  public static function projectStates(): array
  {
    return [
      'visible' => [true, false, false, 2],
      'hidden by a moderator' => [false, false, false, 0],
      'auto hidden' => [true, true, false, 0],
      'uploaded from a debug build' => [true, false, true, 0],
    ];
  }

  public function testRetriedJobDoesNotNotifyTheSameFollowerTwice(): void
  {
    $entity_manager = $this->getEntityManager();
    $entity_manager->getConnection()->beginTransaction();

    try {
      $project_id = $this->createProjectWithFollowers($entity_manager, 3, true, false);
      $handler = $this->createHandler($entity_manager);

      $handler(new NotifyFollowersOfNewProject($project_id));
      $handler(new NotifyFollowersOfNewProject($project_id));

      $this->assertSame(3, $this->countNotifications($entity_manager, $project_id));
    } finally {
      $entity_manager->getConnection()->rollBack();
      $entity_manager->clear();
    }
  }

  private function getEntityManager(): EntityManagerInterface
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);

    return $entity_manager;
  }

  private function createHandler(EntityManagerInterface $entity_manager): NotifyFollowersOfNewProjectHandler
  {
    return new NotifyFollowersOfNewProjectHandler($entity_manager);
  }

  private function createProjectWithFollowers(EntityManagerInterface $entity_manager, int $followers, bool $visible, bool $auto_hidden, bool $debug_build = false): string
  {
    $prefix = 'notify-'.bin2hex(random_bytes(6));
    $owner = $this->createUser($prefix);
    $entity_manager->persist($owner);
    for ($i = 0; $i < $followers; ++$i) {
      $follower = $this->createUser($prefix.'-'.$i);
      $follower->addFollowing($owner);
      $entity_manager->persist($follower);
    }

    $project = new Project();
    $project->setName($prefix);
    $project->setUser($owner);
    $project->setVisible($visible);
    $project->setAutoHidden($auto_hidden);
    $project->setDebugBuild($debug_build);
    $entity_manager->persist($project);
    $entity_manager->flush();

    $project_id = $project->getId();
    $this->assertIsString($project_id);
    $entity_manager->clear();

    return $project_id;
  }

  private function countNotifications(EntityManagerInterface $entity_manager, string $project_id): int
  {
    return (int) $entity_manager->createQuery(
      'SELECT COUNT(n.id) FROM '.NewProjectNotification::class.' n WHERE n.project = :project'
    )->setParameter('project', $project_id)->getSingleScalarResult();
  }

  private function createUser(string $username): User
  {
    $user = new User();
    $user->setUsername($username);
    $user->setEmail($username.'@localhost.org');
    $user->setPassword('hash');
    $user->setEnabled(true);

    return $user;
  }
}
