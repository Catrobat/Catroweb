<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\DBUpdater;

use App\DB\Entity\Project\Project;
use App\DB\EntityRepository\Project\ProjectLikeRepository;
use App\DB\EntityRepository\Project\ProjectRemixRepository;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\System\Commands\DBUpdater\UpdateProjectPopularityCommand;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversClass(UpdateProjectPopularityCommand::class)]
#[Group('unit')]
final class UpdateProjectPopularityCommandTest extends TestCase
{
  public function testScoreUpdatesPreserveStoredEditTimestamps(): void
  {
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE popularity_projects (id VARCHAR(255) PRIMARY KEY, popularity DOUBLE, last_modified_at VARCHAR(255))');
    $timestamp = '2020-01-02 03:04:05';
    foreach (['first', 'second', 'untouched'] as $id) {
      $connection->insert('popularity_projects', ['id' => $id, 'popularity' => 12.5, 'last_modified_at' => $timestamp]);
    }

    $first = new Project();
    $first->setId('first');
    $first->setLastModifiedAt(new \DateTime($timestamp));
    $second = new Project();
    $second->setId('second');
    $second->setLastModifiedAt(new \DateTime($timestamp));
    $repository = $this->createMock(ProjectRepository::class);
    $repository->expects($this->once())->method('countProjects')->willReturn(UpdateProjectPopularityCommand::BATCH_SIZE + 1);
    $repository->expects($this->exactly(2))->method('getProjects')->willReturnCallback(function (?string $flavor, string $version, int $limit, int $offset) use ($connection, $first, $second): array {
      $this->assertSame(UpdateProjectPopularityCommand::BATCH_SIZE, $limit);
      $this->assertSame([12.5, 12.5, 12.5], array_map(floatval(...), $connection->fetchFirstColumn('SELECT popularity FROM popularity_projects ORDER BY id')));

      return match ($offset) {
        0 => [$first],
        UpdateProjectPopularityCommand::BATCH_SIZE => [$second],
        default => throw new \LogicException('Unexpected page offset'),
      };
    });
    $metadata = new ClassMetadata(Project::class);
    $metadata->setPrimaryTable(['name' => 'popularity_projects']);
    $entity_manager = $this->createMock(EntityManagerInterface::class);
    $entity_manager->method('getConnection')->willReturn($connection);
    $entity_manager->expects($this->once())->method('getClassMetadata')->with(Project::class)->willReturn($metadata);
    $entity_manager->expects($this->never())->method('persist');
    $entity_manager->expects($this->never())->method('flush');

    $entity_manager->expects($this->exactly(2))->method('refresh')->willReturnCallback(function (object $project) use ($connection): void {
      $this->assertInstanceOf(Project::class, $project);
      $project->setPopularity((float) $connection->fetchOne('SELECT popularity FROM popularity_projects WHERE id = ?', [$project->getId()]));
    });
    $persister = $this->createMock(ObjectPersisterInterface::class);
    $persister->expects($this->once())->method('replaceMany')->with([$first, $second])->willReturnCallback(function (array $projects) use ($timestamp): void {
      $this->assertSame([87.25, 0.0], array_map(static fn (Project $project): float => $project->getPopularity(), $projects));
      foreach ($projects as $project) {
        $this->assertSame($timestamp, $project->getLastModifiedAt()->format('Y-m-d H:i:s'));
      }
    });

    $command = $this->getMockBuilder(UpdateProjectPopularityCommand::class)
      ->setConstructorArgs([$entity_manager, $repository, $this->createStub(ProjectRemixRepository::class), $this->createStub(ProjectLikeRepository::class), $persister])
      ->onlyMethods(['getMinMaxValues', 'computePopularity'])
      ->getMock()
    ;
    $command->method('getMinMaxValues')->willReturn([]);
    $command->expects($this->exactly(2))->method('computePopularity')->willReturnMap([[$first, [], 87.25], [$second, [], 0.0]]);

    $tester = new CommandTester($command);
    $this->assertSame(Command::SUCCESS, $tester->execute([]));
    $this->assertStringContainsString('Popularity scores have been updated', $tester->getDisplay());
    $this->assertSame(87.25, (float) $connection->fetchOne('SELECT popularity FROM popularity_projects WHERE id = ?', ['first']));
    $this->assertSame(0.0, (float) $connection->fetchOne('SELECT popularity FROM popularity_projects WHERE id = ?', ['second']));
    $this->assertSame(12.5, (float) $connection->fetchOne('SELECT popularity FROM popularity_projects WHERE id = ?', ['untouched']));
    $this->assertSame([$timestamp, $timestamp, $timestamp], $connection->fetchFirstColumn('SELECT last_modified_at FROM popularity_projects ORDER BY id'));
    $this->assertSame($timestamp, $first->getLastModifiedAt()->format('Y-m-d H:i:s'));
    $this->assertSame($timestamp, $second->getLastModifiedAt()->format('Y-m-d H:i:s'));
    $connection->close();
  }
}
