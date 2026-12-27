<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\DBUpdater\CronJobs;

use App\DB\Entity\Project\Project;
use App\System\Commands\DBUpdater\CronJobs\UpdateRandomProjectCategoryCommand;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversClass(UpdateRandomProjectCategoryCommand::class)]
final class UpdateRandomProjectCategoryCommandTest extends KernelTestCase
{
  public function testRenewsTheCategoryWithoutMarkingProjectsAsModified(): void
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $owner = $users->insertUser(['name' => 'random'.uniqid()])->getUserIdentifier();

    // One more than fit into the category, all of them in it before.
    $ids = [];
    for ($i = 0; $i <= 100; ++$i) {
      $ids[] = $projects->insertProject(['owned by' => $owner, 'rand' => 1000 + $i])->getId();
    }
    $entity_manager->createQuery('UPDATE '.Project::class.' p SET p.last_modified_at = :date')
      ->execute(['date' => '2020-01-02 03:04:05'])
    ;

    $reindexed = [];
    $persister = $this->createMock(ObjectPersisterInterface::class);
    $persister->expects($this->once())->method('replaceMany')->willReturnCallback(static function (array $projects) use (&$reindexed): void {
      foreach ($projects as $project) {
        $reindexed[$project->getId()] = $project->getRand();
      }
    });

    $tester = new CommandTester(new UpdateRandomProjectCategoryCommand($entity_manager, $persister));
    $tester->execute([]);
    $tester->assertCommandIsSuccessful();

    $rows = $entity_manager->createQuery('SELECT p.id, p.rand, p.last_modified_at FROM '.Project::class.' p')->getArrayResult();
    $in_category = array_filter(array_column($rows, 'rand', 'id'));
    $this->assertEqualsCanonicalizing(range(1, 100), array_values($in_category));
    foreach ($rows as $row) {
      $this->assertSame('2020-01-02 03:04:05', $row['last_modified_at']->format('Y-m-d H:i:s'));
    }

    // Projects that left the category are re-indexed with 0, too.
    $this->assertSame([], array_diff($ids, array_keys($reindexed)));
    $this->assertEquals($in_category, array_filter($reindexed));
  }

  public function testPicksOnlyProjectsThatPublicListsShow(): void
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $owner = $users->insertUser(['name' => 'random'.uniqid()])->getUserIdentifier();

    $projects->insertProject(['owned by' => $owner]);
    // A hidden project picked last week leaves the category.
    $hidden_id = $projects->insertProject(['owned by' => $owner, 'visible' => 'false', 'rand' => 1000])->getId();
    foreach (['auto_hidden', 'private', 'has_missing_files', 'debug'] as $flag) {
      $projects->insertProject(['owned by' => $owner, $flag => 'true']);
    }

    $reindexed = [];
    $persister = $this->createMock(ObjectPersisterInterface::class);
    $persister->expects($this->once())->method('replaceMany')->willReturnCallback(static function (array $projects) use (&$reindexed): void {
      foreach ($projects as $project) {
        $reindexed[$project->getId()] = $project->getRand();
      }
    });

    $tester = new CommandTester(new UpdateRandomProjectCategoryCommand($entity_manager, $persister));
    $tester->execute([]);
    $tester->assertCommandIsSuccessful();

    // Other tests' projects share the database: check the whole category, not single picks.
    $rows = $entity_manager->createQuery('SELECT p.id, p.rand, p.visible, p.auto_hidden, p.private, p.has_missing_files, p.debug_build FROM '.Project::class.' p')->getArrayResult();
    $listed = array_filter($rows, static fn (array $row): bool => $row['visible'] && !$row['auto_hidden'] && !$row['private'] && !$row['has_missing_files'] && !$row['debug_build']);
    $in_category = array_filter(array_column($rows, 'rand', 'id'));
    $this->assertSame([], array_diff(array_keys($in_category), array_column($listed, 'id')));
    $this->assertCount(min(100, count($listed)), $in_category);
    $this->assertSame(0, $reindexed[$hidden_id]);
  }

  public function testKeepsTheOldCategoryWhenARunFails(): void
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $owner = $users->insertUser(['name' => 'random'.uniqid()])->getUserIdentifier();
    $projects->insertProject(['owned by' => $owner, 'rand' => 1000]);
    $projects->insertProject(['owned by' => $owner, 'rand' => 1001]);

    $connection = $entity_manager->getConnection();
    $sql = 'SELECT id, rand FROM '.$entity_manager->getClassMetadata(Project::class)->getTableName().' ORDER BY id';
    $before = $connection->fetchAllKeyValue($sql);

    // Two queries read the ids, the third one resets the category and the next ones fill it.
    $failing_entity_manager = new class($entity_manager) extends EntityManagerDecorator {
      private int $queries = 0;

      #[\Override]
      public function wrapInTransaction(callable $func): mixed
      {
        return $this->wrapped->wrapInTransaction(fn (): mixed => $func($this));
      }

      #[\Override]
      public function createQueryBuilder(): QueryBuilder
      {
        if (++$this->queries > 4) {
          throw new \RuntimeException('Filling the category failed');
        }

        return parent::createQueryBuilder();
      }
    };
    $persister = $this->createMock(ObjectPersisterInterface::class);
    $persister->expects($this->never())->method('replaceMany');

    try {
      new CommandTester(new UpdateRandomProjectCategoryCommand($failing_entity_manager, $persister))->execute([]);
      $this->fail('The failure must not be hidden.');
    } catch (\RuntimeException $exception) {
      $this->assertSame('Filling the category failed', $exception->getMessage());
    }

    $this->assertSame($before, $connection->fetchAllKeyValue($sql));
  }
}
