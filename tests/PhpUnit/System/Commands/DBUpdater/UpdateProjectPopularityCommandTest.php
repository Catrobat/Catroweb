<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\DBUpdater;

use App\DB\Entity\Project\Project;
use App\DB\EntityRepository\Project\ProjectLikeRepository;
use App\DB\EntityRepository\Project\ProjectRemixRepository;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\System\Commands\DBUpdater\UpdateProjectPopularityCommand;
use Doctrine\DBAL\Connection;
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
    $timestamp = '2020-01-02 03:04:05';
    $stored = ['first' => 12.5, 'second' => 12.5, 'untouched' => 12.5];
    $connection = $this->createMock(Connection::class);
    $connection->expects($this->exactly(2))->method('update')->willReturnCallback(function (string $table, array $data, array $criteria) use (&$stored): int {
      $this->assertSame('popularity_projects', $table);
      $stored[$criteria['id']] = $data['popularity'];

      return 1;
    });

    $first = new Project();
    $first->setId('first');
    $first->setLastModifiedAt(new \DateTime($timestamp));
    $second = new Project();
    $second->setId('second');
    $second->setLastModifiedAt(new \DateTime($timestamp));
    $repository = $this->createMock(ProjectRepository::class);
    $repository->expects($this->once())->method('countProjects')->willReturn(UpdateProjectPopularityCommand::BATCH_SIZE + 1);
    $repository->expects($this->exactly(2))->method('getProjects')->willReturnCallback(function (?string $flavor, string $version, int $limit, int $offset) use (&$stored, $first, $second): array {
      $this->assertSame(UpdateProjectPopularityCommand::BATCH_SIZE, $limit);
      $this->assertSame([12.5, 12.5, 12.5], array_map(floatval(...), $stored));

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

    $entity_manager->expects($this->exactly(2))->method('refresh')->willReturnCallback(function (object $project) use (&$stored): void {
      $this->assertInstanceOf(Project::class, $project);
      $project->setPopularity($stored[$project->getId()]);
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
    $this->assertSame(87.25, $stored['first']);
    $this->assertSame(0.0, $stored['second']);
    $this->assertSame(12.5, $stored['untouched']);
    $this->assertSame($timestamp, $first->getLastModifiedAt()->format('Y-m-d H:i:s'));
    $this->assertSame($timestamp, $second->getLastModifiedAt()->format('Y-m-d H:i:s'));
  }
}
