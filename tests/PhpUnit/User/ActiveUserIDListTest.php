<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\Storage\StorageLifecycleService;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(UserManager::class)]
final class ActiveUserIDListTest extends KernelTestCase
{
  public function testGetActiveUserIDListRequiresUploadedProjectsInsteadOfCountingNullJoinRow(): void
  {
    self::bootKernel();
    $container = self::getContainer();

    $em = $container->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);

    $users = $container->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);

    $projects = $container->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);

    $userManager = $container->get(UserManager::class);
    $this->assertInstanceOf(UserManager::class, $userManager);

    $storage = $container->get(StorageLifecycleService::class);
    $this->assertInstanceOf(StorageLifecycleService::class, $storage);

    $zeroUser = $users->insertUser(['name' => 'oldzero'.uniqid()]);
    $oneUser = $users->insertUser(['name' => 'oldone'.uniqid()]);
    $zeroUser->changeCreatedAt(new \DateTime('-3 years'));
    $oneUser->changeCreatedAt(new \DateTime('-2 years'));
    $em->flush();

    $project = $projects->insertProject(['name' => 'active '.uniqid(), 'owned by' => $oneUser->getUsername()]);
    $zeroId = (string) $zeroUser->getId();
    $oneId = (string) $oneUser->getId();
    $projectId = (string) $project->getId();

    try {
      $em->clear();
      $activeIds = $userManager->getActiveUserIDList(1);

      $this->assertContains($oneId, $activeIds);
      $this->assertNotContains($zeroId, $activeIds);
    } finally {
      $em->clear();
      $projectEntity = $em->find(Project::class, $projectId);
      if ($projectEntity instanceof Project) {
        $storage->hardDeleteProject($projectEntity);
      }
      foreach ([$zeroId, $oneId] as $userId) {
        $userEntity = $em->find(User::class, $userId);
        if ($userEntity instanceof User) {
          $em->remove($userEntity);
        }
      }
      $em->flush();
    }
  }
}
