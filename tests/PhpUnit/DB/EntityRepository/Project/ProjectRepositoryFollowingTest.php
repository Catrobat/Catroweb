<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\Project;

use App\Api\Services\Projects\ProjectsApiLoader;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ProjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(ProjectRepository::class)]
#[CoversClass(ProjectsApiLoader::class)]
final class ProjectRepositoryFollowingTest extends KernelTestCase
{
  public function testGetFollowingProjectsKeysetFiltersAndPaginates(): void
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $connection = $entity_manager->getConnection();
    $connection->beginTransaction();

    try {
      $prefix = 'follow-proj-'.bin2hex(random_bytes(6));
      $viewer = $this->createUser($entity_manager, $prefix.'-viewer');
      $followed = $this->createUser($entity_manager, $prefix.'-followed');
      $hidden_followed = $this->createUser($entity_manager, $prefix.'-hidden');
      $hidden_followed->setProfileHidden(true);
      $stranger = $this->createUser($entity_manager, $prefix.'-stranger');

      $viewer->addFollowing($followed);
      $viewer->addFollowing($hidden_followed);

      $older = $this->createProject($entity_manager, $followed, 'Older', new \DateTime('2026-01-01 10:00:00'));
      $newer = $this->createProject($entity_manager, $followed, 'Newer', new \DateTime('2026-01-02 10:00:00'));
      $this->createProject($entity_manager, $followed, 'Private', new \DateTime('2026-01-03 10:00:00'))->setPrivate(true);
      $this->createProject($entity_manager, $hidden_followed, 'Hidden Author', new \DateTime('2026-01-04 10:00:00'));
      $this->createProject($entity_manager, $stranger, 'Stranger', new \DateTime('2026-01-05 10:00:00'));

      $entity_manager->flush();

      $viewer_id = $viewer->getId();
      $this->assertIsString($viewer_id);

      $repository = self::getContainer()->get(ProjectRepository::class);
      $this->assertInstanceOf(ProjectRepository::class, $repository);

      $page1 = $repository->getFollowingProjectsKeyset($viewer_id, 'pocketcode', '', 1);
      $this->assertCount(1, $page1);
      $this->assertSame($newer->getId(), $page1[0]->getId());

      $page2 = $repository->getFollowingProjectsKeyset($viewer_id, 'pocketcode', '', 5, $page1[0]->getUploadedAt(), $page1[0]->getId());
      $this->assertCount(1, $page2);
      $this->assertSame($older->getId(), $page2[0]->getId());

      $loader = self::getContainer()->get(ProjectsApiLoader::class);
      $this->assertInstanceOf(ProjectsApiLoader::class, $loader);
      $this->assertSame([], $loader->getProjectsKeyset('following', '', 10, 'pocketcode', null, null, null, null));

      $loaded = $loader->getProjectsKeyset('following', '', 10, 'pocketcode', null, null, null, $viewer);
      $this->assertCount(2, $loaded);
      $this->assertSame($newer->getId(), $loaded[0]->getId());
      $this->assertSame($older->getId(), $loaded[1]->getId());
    } finally {
      $connection->rollBack();
      $entity_manager->clear();
    }
  }

  private function createUser(EntityManagerInterface $entity_manager, string $username): User
  {
    $user = new User();
    $user->setUsername($username);
    $user->setEmail($username.'@localhost.org');
    $user->setPassword('hash');
    $user->setEnabled(true);
    $entity_manager->persist($user);

    return $user;
  }

  private function createProject(EntityManagerInterface $entity_manager, User $owner, string $name, \DateTime $uploaded_at): Project
  {
    $project = new Project();
    $project->setUser($owner);
    $project->setName($name);
    $project->setCatrobatVersionName('1.0');
    $project->setLanguageVersion('0.99');
    $project->setUploadIp('127.0.0.1');
    $project->setFilesize(1);
    $project->setVisible(true);
    $project->setUploadLanguage('en');
    $project->setUploadedAt($uploaded_at);
    $entity_manager->persist($project);

    return $project;
  }
}
