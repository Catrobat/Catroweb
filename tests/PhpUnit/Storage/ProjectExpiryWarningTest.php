<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Storage;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\Notifications\ProjectExpiringNotification;
use App\DB\Entity\User\User;
use App\Storage\StorageLifecycleService;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(StorageLifecycleService::class)]
final class ProjectExpiryWarningTest extends KernelTestCase
{
  /** They were warned last year, logged in once and never opened the notification. */
  public function testWarnsOncePerDeadline(): void
  {
    $this->assertWarnsOnceMore(static function (Project $project): void {
      $project->setUploadedAt(new \DateTime('-400 days'));
      $project->getUser()?->setLastLogin(new \DateTime('-360 days'));
    }, '-362 days');
  }

  public function testWarnsAgainAfterAReUploadWithinTheSameWeek(): void
  {
    $this->assertWarnsOnceMore(static function (Project $project): void {
      $project->setUploadedAt(new \DateTime('-1 day'));
      $project->setDebugBuild(true);
    }, '-2 days');
  }

  /**
   * @param \Closure(Project): void $prepare
   */
  private function assertWarnsOnceMore(\Closure $prepare, string $earlier_warning): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);
    $storage = self::getContainer()->get(StorageLifecycleService::class);
    $this->assertInstanceOf(StorageLifecycleService::class, $storage);

    $owner = $users->insertUser(['name' => 'expiring'.bin2hex(random_bytes(6))]);
    $project = $projects->insertProject(['name' => 'expiring', 'owned by' => $owner->getUsername()]);
    $prepare($project);
    $earlier = new ProjectExpiringNotification($owner, $project, 7);
    $em->persist($earlier);
    $em->flush();
    $em->getConnection()->executeStatement('UPDATE CatroNotification SET created_at = ? WHERE id = ?', [new \DateTime($earlier_warning)->format('Y-m-d H:i:s'), $earlier->getId()]);

    $storage->sendExpiryWarnings();
    $this->assertSame(2, $this->countWarnings($em, $owner, $project), 'a new deadline, a new warning');

    $storage->sendExpiryWarnings();
    $this->assertSame(2, $this->countWarnings($em, $owner, $project), 'the next daily run');
  }

  private function countWarnings(EntityManagerInterface $em, User $owner, Project $project): int
  {
    return $em->getRepository(ProjectExpiringNotification::class)->count(['user' => $owner->getId(), 'project' => $project->getId()]);
  }
}
