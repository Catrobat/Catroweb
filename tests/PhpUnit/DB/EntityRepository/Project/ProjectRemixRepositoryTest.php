<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\Project;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Remix\ProjectRemixRelation;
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
}
