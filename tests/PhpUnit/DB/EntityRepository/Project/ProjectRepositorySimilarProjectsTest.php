<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\Project;

use App\DB\Entity\Project\Extension;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Tag;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\Storage\StorageLifecycleService;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(ProjectRepository::class)]
#[Group('integration')]
final class ProjectRepositorySimilarProjectsTest extends KernelTestCase
{
  public function testFindSimilarProjectsRanksFiltersAndPaginatesWithScoreKeysetCursor(): void
  {
    self::bootKernel();
    $container = self::getContainer();

    $em = $container->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);

    $fixtures = $container->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $fixtures);

    $repository = $container->get(ProjectRepository::class);
    $this->assertInstanceOf(ProjectRepository::class, $repository);

    $storage = $container->get(StorageLifecycleService::class);
    $this->assertInstanceOf(StorageLifecycleService::class, $storage);

    $suffix = uniqid('', true);
    $author = $this->createUser($em, 'sim-author-'.$suffix);
    $otherA = $this->createUser($em, 'sim-other-a-'.$suffix);
    $otherB = $this->createUser($em, 'sim-other-b-'.$suffix);
    $minorViewer = $this->createUser($em, 'sim-minor-'.$suffix, true);

    $sharedTag = (new Tag())
      ->setInternalTitle('sim-tag-'.$suffix)
      ->setTitleLtmCode('tag_'.$suffix)
      ->setEnabled(true)
    ;
    $em->persist($sharedTag);

    $sharedExtension = (new Extension())
      ->setInternalTitle('sim-ext-'.$suffix)
      ->setTitleLtmCode('ext_'.$suffix)
      ->setEnabled(true)
    ;
    $em->persist($sharedExtension);

    $pocketcodeExtension = (new Extension())
      ->setInternalTitle('pocketcode')
      ->setTitleLtmCode('ext_pocketcode_'.$suffix)
      ->setEnabled(true)
    ;
    $em->persist($pocketcodeExtension);
    $em->flush();

    $conn = $em->getConnection();
    $createdProjectIds = [];

    try {
      $source = $fixtures->insertProject([
        'name' => 'source '.$suffix,
        'owned by' => $author->getUsername(),
        'flavor' => 'pocketcode',
        'language version' => '1.0',
      ]);
      $source->addTag($sharedTag);
      $source->addExtension($sharedExtension);
      $createdProjectIds[] = (string) $source->getId();

      $extMatch = $fixtures->insertProject([
        'name' => 'ext-match '.$suffix,
        'owned by' => $otherA->getUsername(),
        'flavor' => 'luna',
        'downloads' => 1,
        'language version' => '1.0',
      ]);
      $extMatch->addExtension($sharedExtension);
      $extMatch->addExtension($pocketcodeExtension);
      $createdProjectIds[] = (string) $extMatch->getId();

      $tagHighDl = $fixtures->insertProject([
        'name' => 'tag-high-dl '.$suffix,
        'owned by' => $otherA->getUsername(),
        'flavor' => 'pocketcode',
        'downloads' => 50,
        'language version' => '1.0',
      ]);
      $tagHighDl->addTag($sharedTag);
      $createdProjectIds[] = (string) $tagHighDl->getId();

      $tagLowDl = $fixtures->insertProject([
        'name' => 'tag-low-dl '.$suffix,
        'owned by' => $otherB->getUsername(),
        'flavor' => 'pocketcode',
        'downloads' => 5,
        'language version' => '1.0',
      ]);
      $tagLowDl->addTag($sharedTag);
      $createdProjectIds[] = (string) $tagLowDl->getId();

      $bricksMatch = $fixtures->insertProject([
        'name' => 'bricks-match '.$suffix,
        'owned by' => $otherB->getUsername(),
        'flavor' => 'pocketcode',
        'downloads' => 100,
        'language version' => '1.0',
      ]);
      $createdProjectIds[] = (string) $bricksMatch->getId();

      // Excluded candidates across visibility, ownership, debug, flavor, and language version rules.
      $sameAuthor = $fixtures->insertProject([
        'name' => 'same-author '.$suffix,
        'owned by' => $author->getUsername(),
        'flavor' => 'pocketcode',
        'downloads' => 999,
      ]);
      $sameAuthor->addTag($sharedTag);
      $sameAuthor->addExtension($sharedExtension);
      $createdProjectIds[] = (string) $sameAuthor->getId();

      $privateProj = $fixtures->insertProject([
        'name' => 'private '.$suffix,
        'owned by' => $otherA->getUsername(),
        'flavor' => 'pocketcode',
        'private' => 'true',
      ]);
      $privateProj->addExtension($sharedExtension);
      $createdProjectIds[] = (string) $privateProj->getId();

      $invisibleProj = $fixtures->insertProject([
        'name' => 'invisible '.$suffix,
        'owned by' => $otherA->getUsername(),
        'flavor' => 'pocketcode',
        'visible' => 'false',
      ]);
      $invisibleProj->addExtension($sharedExtension);
      $createdProjectIds[] = (string) $invisibleProj->getId();

      $autoHiddenProj = $fixtures->insertProject([
        'name' => 'auto-hidden '.$suffix,
        'owned by' => $otherA->getUsername(),
        'flavor' => 'pocketcode',
      ]);
      $autoHiddenProj->setAutoHidden(true);
      $autoHiddenProj->addExtension($sharedExtension);
      $createdProjectIds[] = (string) $autoHiddenProj->getId();

      $missingFilesProj = $fixtures->insertProject([
        'name' => 'missing-files '.$suffix,
        'owned by' => $otherA->getUsername(),
        'flavor' => 'pocketcode',
      ]);
      $missingFilesProj->setHasMissingFiles(true);
      $missingFilesProj->addExtension($sharedExtension);
      $createdProjectIds[] = (string) $missingFilesProj->getId();

      $debugProj = $fixtures->insertProject([
        'name' => 'debug '.$suffix,
        'owned by' => $otherA->getUsername(),
        'flavor' => 'pocketcode',
        'debug' => 'true',
      ]);
      $debugProj->addExtension($sharedExtension);
      $createdProjectIds[] = (string) $debugProj->getId();

      $wrongFlavorProj = $fixtures->insertProject([
        'name' => 'wrong-flavor '.$suffix,
        'owned by' => $otherA->getUsername(),
        'flavor' => 'embroidery',
      ]);
      $wrongFlavorProj->addExtension($sharedExtension);
      $createdProjectIds[] = (string) $wrongFlavorProj->getId();

      $highVersionProj = $fixtures->insertProject([
        'name' => 'high-version '.$suffix,
        'owned by' => $otherA->getUsername(),
        'flavor' => 'pocketcode',
        'language version' => '2.0',
      ]);
      $highVersionProj->addExtension($sharedExtension);
      $createdProjectIds[] = (string) $highVersionProj->getId();

      $minorNfkOwn = $fixtures->insertProject([
        'name' => 'minor-own-nfk '.$suffix,
        'owned by' => $minorViewer->getUsername(),
        'flavor' => 'pocketcode',
        'not_for_kids' => '1',
        'downloads' => 0,
      ]);
      $minorNfkOwn->addTag($sharedTag);
      $createdProjectIds[] = (string) $minorNfkOwn->getId();

      $em->flush();

      foreach (['SetXBrick_'.$suffix, 'WaitBrick_'.$suffix] as $brickType) {
        $conn->insert('project_brick_usage', [
          'project_id' => $source->getId(),
          'brick_type' => $brickType,
          'count' => 1,
        ]);
        $conn->insert('project_brick_usage', [
          'project_id' => $bricksMatch->getId(),
          'brick_type' => $brickType,
          'count' => 3,
        ]);
      }

      $sourceId = (string) $source->getId();
      $authorId = (string) $author->getId();
      $extMatchId = (string) $extMatch->getId();
      $tagHighDlId = (string) $tagHighDl->getId();
      $tagLowDlId = (string) $tagLowDl->getId();
      $bricksMatchId = (string) $bricksMatch->getId();
      $debugProjId = (string) $debugProj->getId();
      $minorOwnNfkId = (string) $minorNfkOwn->getId();

      // Adult request: excludes NFK? No, adults see minorNfkOwn too.
      $adultAll = $repository->findSimilarProjectsKeyset(
        $sourceId,
        $authorId,
        'pocketcode',
        '1.0',
        10,
        null,
        null,
        null,
        null,
        [],
        false,
      );

      $this->assertSame(
        [$extMatchId, $tagHighDlId, $tagLowDlId, $minorOwnNfkId, $bricksMatchId],
        array_map(static fn (Project $project): string => (string) $project->getId(), $adultAll['projects']),
      );
      $this->assertSame([
        $extMatchId => 12,
        $tagHighDlId => 8,
        $tagLowDlId => 8,
        $minorOwnNfkId => 8,
        $bricksMatchId => 4,
      ], $adultAll['scores']);

      // Minor viewer sees their own NFK project, while another NFK project from someone else stays hidden.
      $extMatch->setNotForKids(1);
      $em->flush();

      $minorAll = $repository->findSimilarProjectsKeyset(
        $sourceId,
        $authorId,
        'pocketcode',
        '1.0',
        10,
        null,
        null,
        null,
        $minorViewer->getId(),
        [],
        false,
      );
      $this->assertSame(
        [$tagHighDlId, $tagLowDlId, $minorOwnNfkId, $bricksMatchId],
        array_map(static fn (Project $project): string => (string) $project->getId(), $minorAll['projects']),
      );

      // Debug build request includes debug projects.
      $extMatch->setNotForKids(0);
      $em->flush();

      $withDebug = $repository->findSimilarProjectsKeyset(
        $sourceId,
        $authorId,
        'pocketcode',
        '1.0',
        10,
        null,
        null,
        null,
        null,
        [],
        true,
      );
      $this->assertContains(
        $debugProjId,
        array_map(static fn (Project $project): string => (string) $project->getId(), $withDebug['projects']),
      );

      // Two-page score keyset pagination matches full order without gaps or duplicates.
      $page1 = $repository->findSimilarProjectsKeyset(
        $sourceId,
        $authorId,
        'pocketcode',
        '1.0',
        2,
        null,
        null,
        null,
        $otherA->getId(),
        [$minorOwnNfkId],
        false,
      );
      $this->assertSame(
        [$extMatchId, $tagHighDlId],
        array_map(static fn (Project $project): string => (string) $project->getId(), $page1['projects']),
      );

      $page2 = $repository->findSimilarProjectsKeyset(
        $sourceId,
        $authorId,
        'pocketcode',
        '1.0',
        2,
        $page1['scores'][$tagHighDlId],
        $tagHighDl->getDownloads(),
        $tagHighDlId,
        $otherA->getId(),
        [$minorOwnNfkId],
        false,
      );
      $this->assertSame(
        [$tagLowDlId, $bricksMatchId],
        array_map(static fn (Project $project): string => (string) $project->getId(), $page2['projects']),
      );
    } finally {
      $this->cleanupProjectsAndEntities($em, $storage, $createdProjectIds, [$sharedTag, $sharedExtension, $pocketcodeExtension], [$minorViewer, $otherB, $otherA, $author]);
    }
  }

  public function testFindSimilarProjectsCapsBricksToRarestTwentyAndHandlesEmptySignals(): void
  {
    self::bootKernel();
    $container = self::getContainer();

    $em = $container->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);

    $fixtures = $container->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $fixtures);

    $repository = $container->get(ProjectRepository::class);
    $this->assertInstanceOf(ProjectRepository::class, $repository);

    $storage = $container->get(StorageLifecycleService::class);
    $this->assertInstanceOf(StorageLifecycleService::class, $storage);

    $suffix = uniqid('', true);
    $author = $this->createUser($em, 'brick-author-'.$suffix);
    $other = $this->createUser($em, 'brick-other-'.$suffix);
    $em->flush();

    $conn = $em->getConnection();
    $createdProjectIds = [];

    try {
      $emptySource = $fixtures->insertProject(['name' => 'empty '.$suffix, 'owned by' => $author->getUsername()]);
      $source = $fixtures->insertProject(['name' => 'source-bricks '.$suffix, 'owned by' => $author->getUsername()]);
      $rareMatch = $fixtures->insertProject(['name' => 'rare-match '.$suffix, 'owned by' => $other->getUsername()]);
      $commonOnly = $fixtures->insertProject(['name' => 'common-only '.$suffix, 'owned by' => $other->getUsername()]);
      $fillerA = $fixtures->insertProject(['name' => 'filler-a '.$suffix, 'owned by' => $other->getUsername()]);
      $fillerB = $fixtures->insertProject(['name' => 'filler-b '.$suffix, 'owned by' => $other->getUsername()]);
      $em->flush();

      foreach ([$emptySource, $source, $rareMatch, $commonOnly, $fillerA, $fillerB] as $proj) {
        $createdProjectIds[] = (string) $proj->getId();
      }

      $this->assertSame(['projects' => [], 'scores' => []], $repository->findSimilarProjectsKeyset((string) $emptySource->getId(), $author->getId(), null, '', 10));
      $this->assertSame(['projects' => [], 'scores' => []], $repository->findSimilarProjectsKeyset((string) $source->getId(), $author->getId(), null, '', 0));

      $commonBrick = '00_CommonBrick_'.$suffix;
      foreach ([$source, $commonOnly, $fillerA, $fillerB] as $proj) {
        $conn->insert('project_brick_usage', [
          'project_id' => $proj->getId(),
          'brick_type' => $commonBrick,
          'count' => 1,
        ]);
      }

      for ($i = 1; $i <= 20; ++$i) {
        $brick = sprintf('RareBrick_%02d_%s', $i, $suffix);
        $conn->insert('project_brick_usage', [
          'project_id' => $source->getId(),
          'brick_type' => $brick,
          'count' => 1,
        ]);
        if (1 === $i) {
          $conn->insert('project_brick_usage', [
            'project_id' => $rareMatch->getId(),
            'brick_type' => $brick,
            'count' => 1,
          ]);
        }
      }

      $result = $repository->findSimilarProjectsKeyset(
        (string) $source->getId(),
        $author->getId(),
        null,
        '',
        10,
        null,
        null,
        null,
        null,
        [(string) $fillerA->getId(), (string) $fillerB->getId()],
        false,
      );

      $this->assertSame([(string) $rareMatch->getId()], array_map(static fn (Project $p): string => (string) $p->getId(), $result['projects']));
      $this->assertSame([(string) $rareMatch->getId() => 2], $result['scores']);
    } finally {
      $this->cleanupProjectsAndEntities($em, $storage, $createdProjectIds, [], [$other, $author]);
    }
  }

  private function createUser(EntityManagerInterface $em, string $username, bool $isMinor = false): User
  {
    $user = new User();
    $user->setUsername($username);
    $user->setEmail($username.'@localhost.org');
    $user->setPassword('hash');
    $user->setEnabled(true);
    if ($isMinor) {
      $user->setMinor(true);
    }
    $em->persist($user);

    return $user;
  }

  /**
   * @param list<string>        $projectIds
   * @param list<Tag|Extension> $taxonomies
   * @param list<User>          $users
   */
  private function cleanupProjectsAndEntities(
    EntityManagerInterface $em,
    StorageLifecycleService $storage,
    array $projectIds,
    array $taxonomies,
    array $users,
  ): void {
    $conn = $em->getConnection();
    $em->clear();

    foreach ($projectIds as $projectId) {
      $conn->delete('project_brick_usage', ['project_id' => $projectId]);
      $conn->delete('program_tag', ['program_id' => $projectId]);
      $conn->delete('program_extension', ['program_id' => $projectId]);
      $project = $em->find(Project::class, $projectId);
      if ($project instanceof Project) {
        $storage->hardDeleteProject($project);
      }
    }

    foreach ($taxonomies as $entity) {
      $entityId = $entity->getId();
      if (null !== $entityId && null !== ($managed = $em->find($entity::class, $entityId))) {
        $em->remove($managed);
      }
    }

    foreach ($users as $user) {
      $userId = $user->getId();
      if (null !== $userId && ($managed = $em->find(User::class, $userId)) instanceof User) {
        $em->remove($managed);
      }
    }

    $em->flush();
  }
}
