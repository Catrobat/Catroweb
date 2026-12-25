<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Projects;

use App\Api\Services\Projects\ProjectsApiLoader;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ExtensionRepository;
use App\DB\EntityRepository\Project\Special\FeaturedRepository;
use App\DB\EntityRepository\Project\TagRepository;
use App\Project\CatrobatFile\ExtractedFileRepository;
use App\Project\CatrobatFile\ProjectFileRepository;
use App\Project\CatrobatFile\ProjectZipReconstructor;
use App\Project\CodeStatistics\CodeStatisticsService;
use App\Project\ProjectManager;
use App\Project\ProjectSearchService;
use App\Storage\FileHelper;
use App\System\Testing\PhpUnit\Extension\BootstrapExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * @internal
 */
#[CoversClass(ProjectsApiLoader::class)]
class ProjectsApiLoaderTest extends TestCase
{
  private string $extract_dir;

  private Stub&ProjectFileRepository $file_repository;

  private Stub&ExtractedFileRepository $extracted_file_repository;

  private Stub&ProjectZipReconstructor $reconstructor;

  #[\Override]
  protected function setUp(): void
  {
    $this->extract_dir = BootstrapExtension::$CACHE_DIR.'loader_extract/';
    new Filesystem()->mkdir($this->extract_dir);

    $this->file_repository = $this->createStub(ProjectFileRepository::class);
    $this->extracted_file_repository = $this->createStub(ExtractedFileRepository::class);
    $this->extracted_file_repository->method('getBaseDir')->willReturnCallback(fn (string $id): string => $this->extract_dir.$id.'/');
    $this->reconstructor = $this->createStub(ProjectZipReconstructor::class);
  }

  /**
   * @throws \Exception
   */
  #[\Override]
  protected function tearDown(): void
  {
    FileHelper::removeDirectory($this->extract_dir);
  }

  #[Group('unit')]
  public function testMissingProjectFilesThrowAndLogOneWarning(): void
  {
    $this->file_repository->method('checkIfProjectZipFileExists')->willReturn(false);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning')->with($this->anything(), ['project_id' => 'gone']);
    $logger->expects($this->never())->method('error');

    $this->expectException(FileNotFoundException::class);
    $this->loader($logger)->getProjectCatrobatZipFile('gone');
  }

  #[Group('unit')]
  public function testExistingZipIsReturned(): void
  {
    $zip = $this->extract_dir.'existing.catrobat';
    file_put_contents($zip, 'zip');
    $this->file_repository->method('checkIfProjectZipFileExists')->willReturn(true);
    $this->file_repository->method('getProjectZipFile')->willReturn(new File($zip));

    $file = $this->loader($this->createStub(LoggerInterface::class))->getProjectCatrobatZipFile('existing');

    $this->assertInstanceOf(File::class, $file);
    $this->assertSame($zip, $file->getPathname());
  }

  #[Group('unit')]
  public function testUnexpectedFailureLogsErrorWithException(): void
  {
    new Filesystem()->mkdir($this->extract_dir.'broken');
    file_put_contents($this->extract_dir.'broken/code.xml', '<program/>');
    $failure = new \RuntimeException('zip failed');
    $this->file_repository->method('checkIfProjectZipFileExists')->willReturn(false);
    $this->file_repository->method('zipProject')->willThrowException($failure);
    $this->reconstructor->method('reconstruct')->willReturn(null);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error')->with($this->anything(), ['project_id' => 'broken', 'exception' => $failure]);
    $logger->expects($this->never())->method('warning');

    $this->assertNull($this->loader($logger)->getProjectCatrobatZipFile('broken'));
  }

  #[Group('unit')]
  public function testGetRecommendedProjectsReturnsEmptyWhenProjectIsMissing(): void
  {
    $project_manager = $this->createMock(ProjectManager::class);
    $project_manager->expects($this->once())->method('getProjectByID')->with('missing', true)->willReturn([]);
    $project_manager->expects($this->never())->method('getMoreProjectsFromUser');
    $project_manager->expects($this->never())->method('getMoreProjectsFromUserKeyset');

    $loader = $this->loader($this->createStub(LoggerInterface::class), $project_manager);

    $this->assertSame([], $loader->getRecommendedProjects('missing', 'more_from_user', '1.0', 10, 0, 'pocketcode', null));
    $this->assertSame([], $loader->getRecommendedProjects('missing', 'similar', '1.0', 10, 0, 'pocketcode', null));
    $this->assertSame([], $loader->getRecommendedProjectsKeyset('missing', 'also_downloaded', '1.0', 10, 'pocketcode'));
  }

  #[Group('unit')]
  public function testGetRecommendedProjectsReturnsEmptyWhenExampleHasNullBaseProject(): void
  {
    $example = $this->createStub(Project::class);
    $example->method('isExample')->willReturn(true);
    $example->method('getProject')->willReturn(null);

    $project_manager = $this->createMock(ProjectManager::class);
    $project_manager->expects($this->exactly(2))->method('getProjectByID')->with('ex1', true)->willReturn([$example]);
    $project_manager->expects($this->never())->method('getMoreProjectsFromUser');
    $project_manager->expects($this->never())->method('getMoreProjectsFromUserKeyset');

    $loader = $this->loader($this->createStub(LoggerInterface::class), $project_manager);

    $this->assertSame([], $loader->getRecommendedProjects('ex1', 'more_from_user', '1.0', 10, 0, 'pocketcode', null));
    $this->assertSame([], $loader->getRecommendedProjectsKeyset('ex1', 'more_from_user', '1.0', 10, 'pocketcode'));
  }

  #[Group('unit')]
  public function testGetRecommendedProjectsReturnsEmptyWhenOwnerOrIdIsNull(): void
  {
    $no_user = $this->createStub(Project::class);
    $no_user->method('isExample')->willReturn(false);
    $no_user->method('getUser')->willReturn(null);

    $user_without_id = $this->createStub(User::class);
    $user_without_id->method('getId')->willReturn(null);
    $project_no_id = $this->createStub(Project::class);
    $project_no_id->method('isExample')->willReturn(false);
    $project_no_id->method('getUser')->willReturn($user_without_id);

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('getProjectByID')->willReturnMap([
      ['p-no-user', true, [$no_user]],
      ['p-no-id', true, [$project_no_id]],
    ]);

    $loader = $this->loader($this->createStub(LoggerInterface::class), $project_manager);

    $this->assertSame([], $loader->getRecommendedProjects('p-no-user', 'more_from_user', '1.0', 10, 0, 'pocketcode', null));
    $this->assertSame([], $loader->getRecommendedProjects('p-no-id', 'more_from_user', '1.0', 10, 0, 'pocketcode', null));
    $this->assertSame([], $loader->getRecommendedProjectsKeyset('p-no-user', 'more_from_user', '1.0', 10, 'pocketcode'));
  }

  #[Group('unit')]
  public function testGetRecommendedProjectsResolvesOwnerForRegularAndExampleProjects(): void
  {
    $owner = $this->createStub(User::class);
    $owner->method('getId')->willReturn('u1');

    $base_project = $this->createStub(Project::class);
    $base_project->method('isExample')->willReturn(false);
    $base_project->method('getUser')->willReturn($owner);

    $example_project = $this->createStub(Project::class);
    $example_project->method('isExample')->willReturn(true);
    $example_project->method('getProject')->willReturn($base_project);

    $recommended = $this->createStub(Project::class);

    $project_manager = $this->createMock(ProjectManager::class);
    $project_manager->method('getProjectByID')->willReturnMap([
      ['ex-ok', true, [$example_project]],
      ['p-ok', true, [$base_project]],
    ]);
    $project_manager->expects($this->once())
      ->method('getMoreProjectsFromUser')
      ->with('u1', 'ex-ok', 10, 0, 'pocketcode', '1.0')
      ->willReturn([$recommended])
    ;
    $project_manager->expects($this->once())
      ->method('getMoreProjectsFromUserKeyset')
      ->with('u1', 'p-ok', 'pocketcode', '1.0', 10, null, null)
      ->willReturn([$recommended])
    ;
    $project_manager->method('filterNotSafeForMinors')->willReturnArgument(0);

    $loader = $this->loader($this->createStub(LoggerInterface::class), $project_manager);

    $this->assertSame([$recommended], $loader->getRecommendedProjects('ex-ok', 'more_from_user', '1.0', 10, 0, 'pocketcode', null));
    $this->assertSame([$recommended], $loader->getRecommendedProjectsKeyset('p-ok', 'more_from_user', '1.0', 10, 'pocketcode'));
  }

  #[Group('unit')]
  public function testGetClientIpHandlesMissingAndPresentRequest(): void
  {
    $loader_without_request = $this->loader($this->createStub(LoggerInterface::class));
    $this->assertNull($loader_without_request->getClientIp());

    $stack = new RequestStack();
    $stack->push(Request::create('/', 'GET', server: ['REMOTE_ADDR' => '192.0.2.10']));
    $loader_with_request = $this->loader($this->createStub(LoggerInterface::class), request_stack: $stack);
    $this->assertSame('192.0.2.10', $loader_with_request->getClientIp());
  }

  #[Group('unit')]
  public function testGetProjectCatrobatZipFileDoesNotZipWithoutCodeXml(): void
  {
    $project_id = 'missing-code-xml';
    $extracted_dir = $this->extract_dir.$project_id;
    (new Filesystem())->mkdir($extracted_dir);

    $this->reconstructor->method('reconstruct')->willReturn(null);

    $file_repository = $this->createMock(ProjectFileRepository::class);
    $file_repository->method('checkIfProjectZipFileExists')->willReturn(false);
    $file_repository->expects($this->never())->method('zipProject');

    $loader = new ProjectsApiLoader(
      $this->createStub(ProjectManager::class),
      $this->createStub(ProjectSearchService::class),
      $this->createStub(FeaturedRepository::class),
      $this->createStub(TagRepository::class),
      $this->createStub(ExtensionRepository::class),
      new RequestStack(),
      $this->createStub(CodeStatisticsService::class),
      $file_repository,
      $this->extracted_file_repository,
      $this->createStub(LoggerInterface::class),
      $this->reconstructor,
    );

    $this->assertNull($loader->getProjectCatrobatZipFile($project_id));
  }

  #[Group('unit')]
  public function testGetProjectCatrobatZipFileZipsWhenCodeXmlExistsWithoutMappings(): void
  {
    $project_id = 'no-mappings-with-code';
    $extracted_dir = $this->extract_dir.$project_id;
    (new Filesystem())->mkdir($extracted_dir);
    file_put_contents($extracted_dir.'/code.xml', '<program/>');
    $zip_path = $this->extract_dir.$project_id.'.catrobat';
    file_put_contents($zip_path, 'zip');

    $this->reconstructor->method('reconstruct')->willReturn(null);

    $file_repository = $this->createMock(ProjectFileRepository::class);
    $file_repository->method('checkIfProjectZipFileExists')->willReturn(false);
    $file_repository->expects($this->once())->method('zipProject')->with($extracted_dir.'/', $project_id);
    $file_repository->method('getProjectZipFile')->willReturn(new File($zip_path));

    /** @var \ArrayObject<int, string> $seen_locks */
    $seen_locks = new \ArrayObject();
    $locks = new LockFactory(new class($seen_locks) extends InMemoryStore {
      /** @param \ArrayObject<int, string> $seen_locks */
      public function __construct(private readonly \ArrayObject $seen_locks)
      {
      }

      #[\Override]
      public function save(Key $key): void
      {
        $this->seen_locks->append((string) $key);
        parent::save($key);
      }
    });

    $loader = new ProjectsApiLoader(
      $this->createStub(ProjectManager::class),
      $this->createStub(ProjectSearchService::class),
      $this->createStub(FeaturedRepository::class),
      $this->createStub(TagRepository::class),
      $this->createStub(ExtensionRepository::class),
      new RequestStack(),
      $this->createStub(CodeStatisticsService::class),
      $file_repository,
      $this->extracted_file_repository,
      $this->createStub(LoggerInterface::class),
      $this->reconstructor,
      $locks,
    );

    $this->assertInstanceOf(File::class, $loader->getProjectCatrobatZipFile($project_id));
    $this->assertSame([ProjectZipReconstructor::lockName($project_id)], $seen_locks->getArrayCopy());
  }

  #[Group('unit')]
  public function testGetSimilarProjectsKeysetReturnsEmptyWhenProjectMissingOrExampleHasNullBase(): void
  {
    $orphan_example = $this->createStub(Project::class);
    $orphan_example->method('isExample')->willReturn(true);
    $orphan_example->method('getProject')->willReturn(null);

    $project_manager = $this->createMock(ProjectManager::class);
    $project_manager->expects($this->exactly(2))
      ->method('getProjectByID')
      ->willReturnMap([
        ['missing', true, []],
        ['ex-orphan', true, [$orphan_example]],
      ])
    ;
    $project_manager->expects($this->never())->method('getSimilarProjectsKeyset');

    $loader = $this->loader($this->createStub(LoggerInterface::class), $project_manager);

    $this->assertSame(['projects' => [], 'scores' => []], $loader->getSimilarProjectsKeyset('missing', '1.0', 10, 'pocketcode'));
    $this->assertSame(['projects' => [], 'scores' => []], $loader->getSimilarProjectsKeyset('ex-orphan', '1.0', 10, 'pocketcode'));
  }

  #[Group('unit')]
  public function testGetSimilarProjectsKeysetResolvesExampleBaseProjectAndForwardsCursor(): void
  {
    $owner = $this->createStub(User::class);
    $owner->method('getId')->willReturn('user-1');

    $base = $this->createStub(Project::class);
    $base->method('isExample')->willReturn(false);
    $base->method('getId')->willReturn('base-42');
    $base->method('getUser')->willReturn($owner);

    $example = $this->createStub(Project::class);
    $example->method('isExample')->willReturn(true);
    $example->method('getProject')->willReturn($base);

    $similar = $this->createStub(Project::class);
    $expected = ['projects' => [$similar], 'scores' => ['sim-1' => 14]];

    $project_manager = $this->createMock(ProjectManager::class);
    $project_manager->expects($this->exactly(2))->method('getProjectByID')->with('ex-1', true)->willReturn([$example]);
    $project_manager->expects($this->exactly(2))
      ->method('getSimilarProjectsKeyset')
      ->willReturnCallback(function (
        string $source_id,
        ?string $exclude_user_id,
        string $flavor,
        string $max_version,
        int $limit,
        ?int $cursor_score,
        ?int $cursor_downloads,
        ?string $cursor_id,
        array $excluded,
      ) use ($expected): array {
        $this->assertSame('base-42', $source_id);
        $this->assertSame('user-1', $exclude_user_id);
        $this->assertSame('pocketcode', $flavor);
        $this->assertSame('1.5', $max_version);
        $this->assertSame(10, $limit);
        $this->assertSame(['ex-1'], $excluded);

        if (null !== $cursor_id) {
          $this->assertSame(16, $cursor_score);
          $this->assertSame(40, $cursor_downloads);
          $this->assertSame('prev-9', $cursor_id);
        }

        return $expected;
      })
    ;

    $loader = $this->loader($this->createStub(LoggerInterface::class), $project_manager);

    $this->assertSame($expected, $loader->getSimilarProjectsKeyset('ex-1', '1.5', 10, 'pocketcode', 16, 40, 'prev-9'));
    $this->assertSame([$similar], $loader->getRecommendedProjectsKeyset('ex-1', 'similar', '1.5', 10, 'pocketcode'));
  }

  private function loader(LoggerInterface $logger, ?ProjectManager $project_manager = null, ?RequestStack $request_stack = null): ProjectsApiLoader
  {
    return new ProjectsApiLoader(
      $project_manager ?? $this->createStub(ProjectManager::class),
      $this->createStub(ProjectSearchService::class),
      $this->createStub(FeaturedRepository::class),
      $this->createStub(TagRepository::class),
      $this->createStub(ExtensionRepository::class),
      $request_stack ?? new RequestStack(),
      $this->createStub(CodeStatisticsService::class),
      $this->file_repository,
      $this->extracted_file_repository,
      $logger,
      $this->reconstructor,
    );
  }
}
