<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Storage;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Special\ExampleProject;
use App\DB\Entity\Project\Special\FeaturedProject;
use App\DB\Entity\User\User;
use App\Storage\StorageLifecycleService;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A project that was ever featured, used as an example or approved by someone must stay deletable (#8456).
 *
 * @internal
 */
#[CoversClass(StorageLifecycleService::class)]
final class ProjectDeletionForeignKeysTest extends KernelTestCase
{
  public function testProjectThatWasFeaturedAndUsedAsExampleCanBeDeleted(): void
  {
    $em = $this->entityManager();
    $owner = $this->users()->insertUser(['name' => 'featured'.bin2hex(random_bytes(6))]);
    $project = $this->projects()->insertProject(['name' => 'featured', 'owned by' => $owner->getUsername()]);
    $project_id = $project->getId();

    $featured = new FeaturedProject()->setProject($project)->setImageType('jpg')->setActive(false);
    $example = new ExampleProject()->setProject($project)->setImageType('jpg')->setActive(false);
    $em->persist($featured);
    $em->persist($example);
    $em->flush();
    $featured_id = $featured->getId();
    $example_id = $example->getId();

    $storage = self::getContainer()->get(StorageLifecycleService::class);
    $this->assertInstanceOf(StorageLifecycleService::class, $storage);
    $storage->hardDeleteProject($project);
    $em->clear();

    $this->assertNull($em->find(Project::class, $project_id));
    // The entries stay, only without the project: the foreign keys must not cascade.
    $kept_featured = $em->find(FeaturedProject::class, $featured_id);
    $kept_example = $em->find(ExampleProject::class, $example_id);
    $this->assertInstanceOf(FeaturedProject::class, $kept_featured);
    $this->assertInstanceOf(ExampleProject::class, $kept_example);
    $this->assertNull($kept_featured->getProject());
    $this->assertNull($kept_example->getProject());
  }

  public function testUserWhoApprovedAProjectCanBeDeleted(): void
  {
    $em = $this->entityManager();
    $owner = $this->users()->insertUser(['name' => 'owner'.bin2hex(random_bytes(6))]);
    $moderator = $this->users()->insertUser(['name' => 'moderator'.bin2hex(random_bytes(6))]);
    $project = $this->projects()->insertProject(['name' => 'approved', 'owned by' => $owner->getUsername()]);
    $project->setApprovedByUser($moderator);
    $em->flush();
    $project_id = $project->getId();
    $moderator_id = $moderator->getId();

    $user_manager = self::getContainer()->get(UserManager::class);
    $this->assertInstanceOf(UserManager::class, $user_manager);
    $user_manager->delete($moderator);
    $em->clear();

    $this->assertNull($em->find(User::class, $moderator_id));
    $kept_project = $em->find(Project::class, $project_id);
    $this->assertInstanceOf(Project::class, $kept_project);
    $this->assertNull($kept_project->getApprovedByUser());
  }

  private function entityManager(): EntityManagerInterface
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);

    return $em;
  }

  private function users(): UserDataFixtures
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);

    return $users;
  }

  private function projects(): ProjectDataFixtures
  {
    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);

    return $projects;
  }
}
