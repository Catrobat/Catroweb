<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Projects;

use App\Api\Services\Projects\ProjectsResponseManager;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Special\ExampleProject;
use App\DB\Entity\Project\Special\FeaturedProject;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ProjectLikeRepository;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\Project\ProjectManager;
use App\Storage\ImageRepository;
use App\Storage\StorageLifecycleService;
use App\Utils\ElapsedTimeStringFormatter;
use OpenAPI\Server\Service\SerializerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(ProjectsResponseManager::class)]
#[Group('unit')]
class ProjectsResponseManagerTest extends TestCase
{
  private ProjectsResponseManager $response_manager;

  #[\Override]
  protected function setUp(): void
  {
    $this->response_manager = $this->createResponseManager($this->createStub(ProjectManager::class));
  }

  public function testFeaturedProjectWithoutProjectAndUrlDoesNotThrow(): void
  {
    $featured = new FeaturedProject();

    $response = $this->response_manager->createFeaturedProjectResponse($featured, 'project_id,name,author,project_url,url');

    $this->assertSame('', $response->getProjectId());
    $this->assertSame('', $response->getName());
    $this->assertSame('', $response->getAuthor());
    $this->assertNull($response->getProjectUrl());
    $this->assertSame('', $response->getUrl());
  }

  public function testFeaturedProjectWithoutUrlFallsBackToProjectLocation(): void
  {
    $featured = new FeaturedProject();
    $featured->setProject($this->createProject('project-1'));

    $response = $this->response_manager->createFeaturedProjectResponse($featured, 'project_url,url');

    $this->assertSame('https://share.test/pocketcode/project/project-1', $response->getUrl());
    $this->assertSame('https://share.test/pocketcode/project/project-1', $response->getProjectUrl());
  }

  public function testFeaturedProjectWithUrlKeepsUrlAndStillExposesProjectUrl(): void
  {
    $featured = new FeaturedProject();
    $featured->setProject($this->createProject('project-1'));
    $featured->setUrl('https://example.com/banner');

    $response = $this->response_manager->createFeaturedProjectResponse($featured, 'project_url,url');

    $this->assertSame('https://example.com/banner', $response->getUrl());
    $this->assertSame('https://share.test/pocketcode/project/project-1', $response->getProjectUrl());
  }

  public function testFeaturedProjectWithUrlAndWithoutProjectHasNoProjectUrl(): void
  {
    $featured = new FeaturedProject();
    $featured->setUrl('https://example.com/banner');

    $response = $this->response_manager->createFeaturedProjectResponse($featured, 'project_url,url');

    $this->assertSame('https://example.com/banner', $response->getUrl());
    $this->assertNull($response->getProjectUrl());
  }

  public function testExampleProjectWithoutProjectYieldsEmptyResponse(): void
  {
    $response = $this->response_manager->createProjectDataResponse(new ExampleProject(), 'id,name,author,project_url');

    $this->assertNull($response->getId());
    $this->assertNull($response->getName());
    $this->assertNull($response->getAuthor());
    $this->assertNull($response->getProjectUrl());
  }

  public function testExampleProjectExposesNotForKidsOfItsProject(): void
  {
    $project = $this->createProject('project-1');
    $example = new ExampleProject();
    $example->setProject($project);

    foreach ([0, 1, Project::NOT_FOR_KIDS_MODERATOR] as $not_for_kids) {
      $project->setNotForKids($not_for_kids);

      $response = $this->response_manager->createProjectDataResponse($example, 'not_for_kids');

      $this->assertSame($not_for_kids, $response->getNotForKids());
    }
  }

  public function testProjectWithoutUserHasEmptyAuthor(): void
  {
    $response = $this->response_manager->createProjectDataResponse($this->createProject('project-1'), 'id,author,author_id');

    $this->assertSame('project-1', $response->getId());
    $this->assertSame('', $response->getAuthor());
    $this->assertNull($response->getAuthorId());
  }

  public function testProjectWithUserExposesAuthor(): void
  {
    $user = new User();
    $user->setUsername('catrobat');
    $project = $this->createProject('project-1')->setUser($user);

    $response = $this->response_manager->createProjectDataResponse($project, 'author,project_url');

    $this->assertSame('catrobat', $response->getAuthor());
    $this->assertSame('https://share.test/pocketcode/project/project-1', $response->getProjectUrl());
  }

  public function testProjectsListSkipsOrphanedExamples(): void
  {
    $example = new ExampleProject();
    $example->setProject($this->createProject('project-2'));

    $response = $this->response_manager->createProjectsListResponse(
      [$this->createProject('project-1'), new ExampleProject(), $example],
      10,
      'id,project_url',
    );

    $this->assertSame(['project-1', 'project-2'], array_map(static fn ($entry) => $entry->getId(), $response->getData() ?? []));
    $this->assertFalse($response->isHasMore());
    $this->assertNull($response->getNextCursor());
  }

  public function testProjectsListOffsetCursorCountsSkippedRows(): void
  {
    // Limit 2 plus the look-ahead row: 2 rows are consumed, one of them is skipped.
    $response = $this->response_manager->createProjectsListResponse(
      [$this->createProject('project-1'), new ExampleProject(), $this->createProject('project-3')],
      2,
      'id',
      4,
    );

    $this->assertCount(1, $response->getData() ?? []);
    $this->assertTrue($response->isHasMore());
    $this->assertSame(base64_encode('6'), $response->getNextCursor());
  }

  public function testProjectsListWithOnlyOrphanedExamplesStillOffersNextPage(): void
  {
    $response = $this->response_manager->createProjectsListResponse(
      [new ExampleProject(), new ExampleProject(), $this->createProject('project-3')],
      2,
      'id',
    );

    $this->assertSame([], $response->getData() ?? []);
    $this->assertTrue($response->isHasMore());
    $this->assertSame(base64_encode('2'), $response->getNextCursor());
  }

  public function testProjectsListCountsProjectsHiddenFromMinorsForTheNextPage(): void
  {
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('isHiddenFromCurrentMinor')->willReturnCallback(static fn (Project $project): bool => 'hidden' === $project->getId());

    // Limit 2 plus the look-ahead row: the hidden row is consumed but not shown.
    $response = $this->createResponseManager($project_manager)->createProjectsListResponse(
      [$this->createProject('hidden'), $this->createProject('project-2'), $this->createProject('project-3')],
      2,
      'id',
    );

    $this->assertSame(['project-2'], array_map(static fn ($entry) => $entry->getId(), $response->getData() ?? []));
    $this->assertTrue($response->isHasMore());
    $this->assertSame(base64_encode('2'), $response->getNextCursor());
  }

  public function testProjectsListWithLimitZeroOffersNoCursor(): void
  {
    $response = $this->response_manager->createProjectsListResponse([$this->createProject('project-1')], 0, 'id', 3);

    $this->assertSame([], $response->getData() ?? []);
    $this->assertTrue($response->isHasMore());
    $this->assertNull($response->getNextCursor());
  }

  public function testProjectsDataResponseSkipsOrphanedExamples(): void
  {
    $response = $this->response_manager->createProjectsDataResponse(
      [new ExampleProject(), $this->createProject('project-1')],
      'id',
    );

    $this->assertCount(1, $response);
    $this->assertSame('project-1', $response[0]->getId());
  }

  public function testRetentionExpiryUsesLifecycleExpiryDateForOlderProject(): void
  {
    $uploaded_at = new \DateTime('-45 days');
    $expected_expiry = (clone $uploaded_at)->modify('+90 days');

    $project = $this->createProject('project-45-days');
    $project->setUploadedAt($uploaded_at);

    $storage_lifecycle = $this->createMock(StorageLifecycleService::class);
    $storage_lifecycle
      ->expects($this->once())
      ->method('getRetentionInfo')
      ->with($project)
      ->willReturn(['remaining' => 45, 'tier' => StorageLifecycleService::STANDARD_DAYS, 'expiry' => $expected_expiry])
    ;

    $url_generator = $this->createStub(UrlGeneratorInterface::class);
    $url_generator->method('generate')->willReturn('https://share.test/pocketcode/project/project-45-days');
    $parameter_bag = $this->createStub(ParameterBagInterface::class);
    $parameter_bag->method('get')->willReturn('pocketcode');

    $manager = new ProjectsResponseManager(
      $this->createStub(ElapsedTimeStringFormatter::class),
      $url_generator,
      $parameter_bag,
      $this->createStub(TranslatorInterface::class),
      $this->createStub(SerializerInterface::class),
      $this->createStub(ProjectManager::class),
      $this->createStub(CacheItemPoolInterface::class),
      $this->createStub(ImageRepository::class),
      $storage_lifecycle,
      $this->createStub(ProjectLikeRepository::class),
      $this->createStub(ProjectRepository::class),
    );

    $response = $manager->createProjectDataResponse($project, 'retention_days,retention_expiry');

    $this->assertSame(45, $response->getRetentionDays());
    $this->assertEquals($expected_expiry, $response->getRetentionExpiry());
  }

  public function testCreateSimilarProjectsKeysetResponseEncodesScoreCursorAndSetsHasMore(): void
  {
    $first = $this->createProject('project-1');
    $first->setDownloads(15);
    $second = $this->createProject('project-2');
    $second->setDownloads(7);
    $third = $this->createProject('project-3');
    $third->setDownloads(99);

    $response = $this->response_manager->createSimilarProjectsKeysetResponse(
      [$first, $second, $third],
      ['project-1' => 20, 'project-2' => 8, 'project-3' => 2],
      2,
      'id,name',
    );

    $this->assertSame(['project-1', 'project-2'], array_map(static fn ($entry) => $entry->getId(), $response->getData() ?? []));
    $this->assertTrue($response->isHasMore());
    $this->assertSame(base64_encode('8|7|project-2'), $response->getNextCursor());
  }

  public function testCreateSimilarProjectsKeysetResponseWithoutMoreHasNullCursor(): void
  {
    $only = $this->createProject('project-1');
    $only->setDownloads(3);

    $response = $this->response_manager->createSimilarProjectsKeysetResponse(
      [$only],
      ['project-1' => 12],
      2,
      'id',
    );

    $this->assertSame(['project-1'], array_map(static fn ($entry) => $entry->getId(), $response->getData() ?? []));
    $this->assertFalse($response->isHasMore());
    $this->assertNull($response->getNextCursor());
  }

  private function createResponseManager(ProjectManager $project_manager): ProjectsResponseManager
  {
    $url_generator = $this->createStub(UrlGeneratorInterface::class);
    $url_generator->method('generate')->willReturnCallback(
      static fn (string $name, array $parameters): string => 'https://share.test/'.$parameters['theme'].'/project/'.$parameters['id']
    );

    $parameter_bag = $this->createStub(ParameterBagInterface::class);
    $parameter_bag->method('get')->willReturn('pocketcode');

    return new ProjectsResponseManager(
      $this->createStub(ElapsedTimeStringFormatter::class),
      $url_generator,
      $parameter_bag,
      $this->createStub(TranslatorInterface::class),
      $this->createStub(SerializerInterface::class),
      $project_manager,
      $this->createStub(CacheItemPoolInterface::class),
      $this->createStub(ImageRepository::class),
      $this->createStub(StorageLifecycleService::class),
      $this->createStub(ProjectLikeRepository::class),
      $this->createStub(ProjectRepository::class),
    );
  }

  private function createProject(string $id): Project
  {
    $project = new Project();
    $project->setId($id);
    $project->setName('Project '.$id);

    return $project;
  }
}
