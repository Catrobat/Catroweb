<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\DBUpdater;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\ProjectLike;
use App\DB\Entity\Project\Remix\ProjectRemixRelation;
use App\DB\Entity\User\User;
use App\System\Commands\DBUpdater\UpdateProjectPopularityCommand;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversClass(UpdateProjectPopularityCommand::class)]
final class UpdateProjectPopularityCommandTest extends KernelTestCase
{
  private const string EDITED_AT = '2020-01-02 03:04:05';

  private EntityManagerInterface $entity_manager;

  private ProjectDataFixtures $projects;

  private User $user;

  #[\Override]
  protected function setUp(): void
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $this->entity_manager = $entity_manager;
    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);
    $this->projects = $projects;
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);

    // The scores are relative to the best project, so no other project may take part.
    $this->entity_manager->createQuery('DELETE FROM '.ProjectLike::class)->execute();
    $this->entity_manager->createQuery('DELETE FROM '.ProjectRemixRelation::class)->execute();
    $this->entity_manager->createQuery('DELETE FROM '.Project::class)->execute();
    $this->entity_manager->clear();
    $this->user = $users->insertUser(['name' => 'popular'.uniqid()]);
  }

  public function testScoresEveryProjectAcrossPagesWithoutMarkingItAsModified(): void
  {
    $best = $this->insertProject(['views' => 100, 'downloads' => 10]);
    $half = $this->insertProject(['views' => 50, 'downloads' => 5]);
    $unused = $this->insertProject(['popularity' => 7]);
    $this->entity_manager->persist(new ProjectLike($best, $this->user, ProjectLike::TYPE_LOVE));
    $this->entity_manager->persist(new ProjectRemixRelation($best, $half, 1));
    $this->entity_manager->flush();
    $this->backdateAllProjects();

    $this->assertEqualsCanonicalizing([$best->getId(), $half->getId(), $unused->getId()], $this->updatePopularity(batch_size: 1));

    // 10 for views, 30 for downloads, 45 for remixes and 15 for reactions
    $this->assertProject(100.0, $best);
    $this->assertProject(20.0, $half);
    $this->assertProject(0.0, $unused);
  }

  public function testReindexesOnlyProjectsWhoseScoreChanged(): void
  {
    $changed = $this->insertProject(['views' => 100]);
    $this->insertProject([]);

    $this->assertSame([$changed->getId()], $this->updatePopularity());
    $this->assertSame([], $this->updatePopularity());
  }

  public function testReindexesSavedScoresWhenALaterPageFails(): void
  {
    $this->insertProject(['views' => 100]);
    $this->insertProject(['views' => 100]);
    $this->insertProject([]);

    // Only writing the scores uses the connection directly.
    $failing_entity_manager = new class($this->entity_manager) extends EntityManagerDecorator {
      private int $writes = 0;

      #[\Override]
      public function getConnection(): Connection
      {
        if (++$this->writes > 1) {
          throw new \RuntimeException('Second page failed');
        }

        return parent::getConnection();
      }
    };

    $reindexed = [];
    $command = new UpdateProjectPopularityCommand($failing_entity_manager, $this->createPersister($reindexed), 1);
    try {
      new CommandTester($command)->execute([]);
      $this->fail('The failure must not be hidden.');
    } catch (\RuntimeException $exception) {
      $this->assertSame('Second page failed', $exception->getMessage());
    }

    $saved = $this->entity_manager->createQuery('SELECT p.id FROM '.Project::class.' p WHERE p.popularity > 0')->getSingleColumnResult();
    $this->assertCount(1, $saved);
    $this->assertSame($saved, $reindexed);
  }

  /**
   * @param array<string, mixed> $config
   */
  private function insertProject(array $config): Project
  {
    return $this->projects->insertProject(['owned by' => $this->user->getUserIdentifier(), ...$config]);
  }

  /**
   * @param int<1, max> $batch_size
   *
   * @return list<string|null> ids of the re-indexed projects
   */
  private function updatePopularity(int $batch_size = UpdateProjectPopularityCommand::BATCH_SIZE): array
  {
    $reindexed = [];
    $tester = new CommandTester(new UpdateProjectPopularityCommand($this->entity_manager, $this->createPersister($reindexed), $batch_size));
    $tester->execute([]);
    $tester->assertCommandIsSuccessful();

    return $reindexed;
  }

  /**
   * @param list<string|null> $reindexed collects the ids of the re-indexed projects
   */
  private function createPersister(array &$reindexed): ObjectPersisterInterface
  {
    $persister = $this->createStub(ObjectPersisterInterface::class);
    $persister->method('replaceMany')->willReturnCallback(static function (array $projects) use (&$reindexed): void {
      foreach ($projects as $project) {
        $reindexed[] = $project->getId();
      }
    });

    return $persister;
  }

  private function backdateAllProjects(): void
  {
    $this->entity_manager->createQuery('UPDATE '.Project::class.' p SET p.last_modified_at = :date')
      ->execute(['date' => self::EDITED_AT])
    ;
  }

  private function assertProject(float $popularity, Project $project): void
  {
    $this->entity_manager->clear();
    $stored = $this->entity_manager->find(Project::class, $project->getId());
    $this->assertInstanceOf(Project::class, $stored);
    $this->assertSame($popularity, $stored->getPopularity());
    $this->assertSame(self::EDITED_AT, $stored->getLastModifiedAt()->format('Y-m-d H:i:s'));
  }
}
