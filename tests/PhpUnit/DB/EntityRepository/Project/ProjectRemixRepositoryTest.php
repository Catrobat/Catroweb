<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\Project;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Remix\ProjectRemixRelation;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ProjectRemixRepository;
use App\Storage\StorageLifecycleService;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(ProjectRemixRepository::class)]
final class ProjectRemixRepositoryTest extends KernelTestCase
{
  public function testRemoveRelationsBetweenProgramIdsDeletesPersistedRelations(): void
  {
    self::bootKernel();
    $container = self::getContainer();

    $em = $container->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);

    $projects = $container->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);

    $repository = $container->get(ProjectRemixRepository::class);
    $this->assertInstanceOf(ProjectRemixRepository::class, $repository);

    $storage = $container->get(StorageLifecycleService::class);
    $this->assertInstanceOf(StorageLifecycleService::class, $storage);

    $ancestor = $projects->insertProject(['name' => 'ancestor '.uniqid()]);
    $descendant = $projects->insertProject(['name' => 'descendant '.uniqid()]);
    $ancestorId = (string) $ancestor->getId();
    $descendantId = (string) $descendant->getId();

    try {
      $relation = new ProjectRemixRelation($ancestor, $descendant, 1);
      $em->persist($relation);
      $em->flush();
      $em->clear();

      $this->assertCount(1, $repository->findBy(['ancestor_id' => $ancestorId, 'descendant_id' => $descendantId]));

      $repository->removeRelationsBetweenProgramIds([$ancestorId], [$descendantId]);
      $em->clear();

      $this->assertCount(0, $repository->findBy(['ancestor_id' => $ancestorId, 'descendant_id' => $descendantId]));
    } finally {
      $em->clear();
      foreach ([$descendantId, $ancestorId] as $projectId) {
        $project = $em->find(Project::class, $projectId);
        if ($project instanceof Project) {
          $storage->hardDeleteProject($project);
        }
      }
    }
  }

  public function testHardDeleteProjectPromotesOrphanedDirectRemixToRootAndKeepsMultiParentRemixNonRoot(): void
  {
    self::bootKernel();
    $container = self::getContainer();

    $em = $container->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);

    $projects = $container->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);

    $repository = $container->get(ProjectRemixRepository::class);
    $this->assertInstanceOf(ProjectRemixRepository::class, $repository);

    $storage = $container->get(StorageLifecycleService::class);
    $this->assertInstanceOf(StorageLifecycleService::class, $storage);

    $owner = new User();
    $owner->setUsername('remix-owner-'.uniqid());
    $owner->setEmail('remix-owner-'.uniqid().'@localhost.org');
    $owner->setPassword('hash');
    $owner->setEnabled(true);
    $em->persist($owner);

    $otherOwner = new User();
    $otherOwner->setUsername('remix-other-'.uniqid());
    $otherOwner->setEmail('remix-other-'.uniqid().'@localhost.org');
    $otherOwner->setPassword('hash');
    $otherOwner->setEnabled(true);
    $em->persist($otherOwner);
    $em->flush();

    $deletedRoot = $projects->insertProject(['name' => 'root-a '.uniqid(), 'owned by' => $owner->getUsername(), 'remix_root' => 'true']);
    $otherRoot = $projects->insertProject(['name' => 'root-d '.uniqid(), 'owned by' => $otherOwner->getUsername(), 'remix_root' => 'true']);
    $orphanedRemix = $projects->insertProject(['name' => 'remix-b '.uniqid(), 'owned by' => $otherOwner->getUsername(), 'remix_root' => 'false']);
    $grandchildRemix = $projects->insertProject(['name' => 'remix-c '.uniqid(), 'owned by' => $otherOwner->getUsername(), 'remix_root' => 'false']);
    $sharedRemix = $projects->insertProject(['name' => 'remix-e '.uniqid(), 'owned by' => $otherOwner->getUsername(), 'remix_root' => 'false']);

    $ownerId = (string) $owner->getId();
    $otherOwnerId = (string) $otherOwner->getId();
    $deletedRootId = (string) $deletedRoot->getId();
    $otherRootId = (string) $otherRoot->getId();
    $orphanedRemixId = (string) $orphanedRemix->getId();
    $grandchildRemixId = (string) $grandchildRemix->getId();
    $sharedRemixId = (string) $sharedRemix->getId();

    try {
      foreach ([
        [$deletedRoot, $deletedRoot, 0],
        [$otherRoot, $otherRoot, 0],
        [$orphanedRemix, $orphanedRemix, 0],
        [$grandchildRemix, $grandchildRemix, 0],
        [$sharedRemix, $sharedRemix, 0],
        [$deletedRoot, $orphanedRemix, 1],
        [$orphanedRemix, $grandchildRemix, 1],
        [$deletedRoot, $grandchildRemix, 2],
        [$deletedRoot, $sharedRemix, 1],
        [$otherRoot, $sharedRemix, 1],
      ] as [$ancestor, $descendant, $depth]) {
        $em->persist(new ProjectRemixRelation($ancestor, $descendant, $depth));
      }
      $em->flush();
      $em->clear();

      // Deleting B first leaves C under A, so C stays non-root.
      $orphanedRemixToDelete = $em->find(Project::class, $orphanedRemixId);
      $this->assertInstanceOf(Project::class, $orphanedRemixToDelete);
      $storage->hardDeleteProject($orphanedRemixToDelete);
      $em->clear();

      $reloadedGrandchild = $em->find(Project::class, $grandchildRemixId);
      $this->assertInstanceOf(Project::class, $reloadedGrandchild);
      $this->assertFalse($reloadedGrandchild->isRemixRoot());

      // Deleting A's user account removes A without hardDeleteProject() and must promote C to root,
      // while keeping E non-root because it still has D as a parent.
      $ownerToDelete = $em->find(User::class, $ownerId);
      $this->assertInstanceOf(User::class, $ownerToDelete);
      $em->remove($ownerToDelete);
      $em->flush();
      $em->clear();

      $reloadedGrandchild = $em->find(Project::class, $grandchildRemixId);
      $this->assertInstanceOf(Project::class, $reloadedGrandchild);
      $this->assertTrue($reloadedGrandchild->isRemixRoot());

      $reloadedShared = $em->find(Project::class, $sharedRemixId);
      $this->assertInstanceOf(Project::class, $reloadedShared);
      $this->assertFalse($reloadedShared->isRemixRoot());

      $descendants = $repository->getGraphDescendantIds([$grandchildRemixId]);
      $this->assertSame([$grandchildRemixId], $descendants);
    } finally {
      $em->clear();
      foreach ([$sharedRemixId, $grandchildRemixId, $orphanedRemixId, $otherRootId, $deletedRootId] as $projectId) {
        $project = $em->find(Project::class, $projectId);
        if ($project instanceof Project) {
          $storage->hardDeleteProject($project);
        }
      }
      foreach ([$ownerId, $otherOwnerId] as $userId) {
        $userToCleanup = $em->find(User::class, $userId);
        if ($userToCleanup instanceof User) {
          $em->remove($userToCleanup);
        }
      }
      $em->flush();
    }
  }

  public function testDeletingAUserWithMultipleProjectsPromotesAllOrphanedRemixes(): void
  {
    self::bootKernel();
    $container = self::getContainer();

    $em = $container->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);

    $projects = $container->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);

    $storage = $container->get(StorageLifecycleService::class);
    $this->assertInstanceOf(StorageLifecycleService::class, $storage);

    $owner = new User();
    $owner->setUsername('remix-multi-owner-'.uniqid());
    $owner->setEmail('remix-multi-owner-'.uniqid().'@localhost.org');
    $owner->setPassword('hash');
    $owner->setEnabled(true);
    $em->persist($owner);

    $otherOwner = new User();
    $otherOwner->setUsername('remix-multi-other-'.uniqid());
    $otherOwner->setEmail('remix-multi-other-'.uniqid().'@localhost.org');
    $otherOwner->setPassword('hash');
    $otherOwner->setEnabled(true);
    $em->persist($otherOwner);
    $em->flush();

    $rootA = $projects->insertProject(['name' => 'multi-root-a '.uniqid(), 'owned by' => $owner->getUsername(), 'remix_root' => 'true']);
    $rootB = $projects->insertProject(['name' => 'multi-root-b '.uniqid(), 'owned by' => $owner->getUsername(), 'remix_root' => 'true']);
    $otherRoot = $projects->insertProject(['name' => 'multi-other-root '.uniqid(), 'owned by' => $otherOwner->getUsername(), 'remix_root' => 'true']);
    $remixOfA = $projects->insertProject(['name' => 'multi-remix-a '.uniqid(), 'owned by' => $otherOwner->getUsername(), 'remix_root' => 'false']);
    $remixOfB = $projects->insertProject(['name' => 'multi-remix-b '.uniqid(), 'owned by' => $otherOwner->getUsername(), 'remix_root' => 'false']);
    $sharedOfB = $projects->insertProject(['name' => 'multi-shared-b '.uniqid(), 'owned by' => $otherOwner->getUsername(), 'remix_root' => 'false']);

    $ownerId = (string) $owner->getId();
    $otherOwnerId = (string) $otherOwner->getId();
    $rootAId = (string) $rootA->getId();
    $rootBId = (string) $rootB->getId();
    $otherRootId = (string) $otherRoot->getId();
    $remixOfAId = (string) $remixOfA->getId();
    $remixOfBId = (string) $remixOfB->getId();
    $sharedOfBId = (string) $sharedOfB->getId();

    try {
      foreach ([
        [$rootA, $rootA, 0],
        [$rootB, $rootB, 0],
        [$otherRoot, $otherRoot, 0],
        [$remixOfA, $remixOfA, 0],
        [$remixOfB, $remixOfB, 0],
        [$sharedOfB, $sharedOfB, 0],
        [$rootA, $remixOfA, 1],
        [$rootB, $remixOfB, 1],
        [$rootB, $sharedOfB, 1],
        [$otherRoot, $sharedOfB, 1],
      ] as [$ancestor, $descendant, $depth]) {
        $em->persist(new ProjectRemixRelation($ancestor, $descendant, $depth));
      }
      $em->flush();
      $em->clear();

      $ownerToDelete = $em->find(User::class, $ownerId);
      $this->assertInstanceOf(User::class, $ownerToDelete);
      $em->remove($ownerToDelete);
      $em->flush();
      $em->clear();

      $reloadedRemixOfA = $em->find(Project::class, $remixOfAId);
      $this->assertInstanceOf(Project::class, $reloadedRemixOfA);
      $this->assertTrue($reloadedRemixOfA->isRemixRoot());

      $reloadedRemixOfB = $em->find(Project::class, $remixOfBId);
      $this->assertInstanceOf(Project::class, $reloadedRemixOfB);
      $this->assertTrue($reloadedRemixOfB->isRemixRoot());

      $reloadedSharedOfB = $em->find(Project::class, $sharedOfBId);
      $this->assertInstanceOf(Project::class, $reloadedSharedOfB);
      $this->assertFalse($reloadedSharedOfB->isRemixRoot());
    } finally {
      $em->clear();
      foreach ([$sharedOfBId, $remixOfBId, $remixOfAId, $otherRootId, $rootBId, $rootAId] as $projectId) {
        $project = $em->find(Project::class, $projectId);
        if ($project instanceof Project) {
          $storage->hardDeleteProject($project);
        }
      }
      foreach ([$ownerId, $otherOwnerId] as $userId) {
        $userToCleanup = $em->find(User::class, $userId);
        if ($userToCleanup instanceof User) {
          $em->remove($userToCleanup);
        }
      }
      $em->flush();
    }
  }
}
