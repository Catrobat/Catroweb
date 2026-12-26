<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project;

use App\DB\Entity\Flavor;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Special\ExampleProject;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ExtensionRepository;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\DB\EntityRepository\Project\Special\ExampleRepository;
use App\DB\EntityRepository\Project\Special\FeaturedRepository;
use App\DB\EntityRepository\Project\TagRepository;
use App\Project\AddProjectRequest;
use App\Project\CatrobatFile\CatrobatFileCompressor;
use App\Project\CatrobatFile\CatrobatFileExtractor;
use App\Project\CatrobatFile\CatrobatFileSanitizer;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use App\Project\CatrobatFile\InvalidCatrobatFileException;
use App\Project\CatrobatFile\ProjectFileRepository;
use App\Project\CatrobatFile\ProjectZipReconstructor;
use App\Project\Event\ProjectAfterInsertEvent;
use App\Project\Event\ProjectBeforeInsertEvent;
use App\Project\Event\ProjectBeforePersistEvent;
use App\Project\Event\ProjectFilesStoredEvent;
use App\Project\ProjectDeduplicationService;
use App\Project\ProjectManager;
use App\Security\Malware\MalwareScanner;
use App\Security\Malware\MalwareScanResult;
use App\Security\Malware\MalwareScanUnavailableException;
use App\Storage\ScreenshotRepository;
use App\User\Notification\NotificationManager;
use App\Utils\RequestHelper;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Exception\ORMException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * @internal
 */
#[CoversClass(ProjectManager::class)]
class ProjectManagerTest extends TestCase
{
  private Stub&ProjectFileRepository $file_repository;

  private Stub&ScreenshotRepository $screenshot_repository;

  private Stub&EntityManager $entity_manager;

  private Stub&EventDispatcherInterface $event_dispatcher;

  private Stub&AddProjectRequest $request;

  private Stub&ExtractedCatrobatFile $extracted_file;

  private Stub&ProjectBeforeInsertEvent $programBeforeInsertEvent;

  private Stub&ProjectAfterInsertEvent $programAfterInsertEvent;

  /**
   * @throws \Exception|Exception
   */
  #[\Override]
  protected function setUp(): void
  {
    // Use stubs for dependencies that only return values (no behavior verification needed)
    $file_extractor = $this->createStub(CatrobatFileExtractor::class);
    $this->createStub(ProjectRepository::class);
    $this->createStub(TagRepository::class);
    $this->createStub(FeaturedRepository::class);
    $this->createStub(ExampleRepository::class);
    $this->createStub(LoggerInterface::class);
    $this->createStub(RequestHelper::class);
    $this->createStub(ExtensionRepository::class);
    $this->createStub(CatrobatFileSanitizer::class);
    $this->createStub(NotificationManager::class);
    $this->createStub(Security::class);
    $user = $this->createStub(User::class);
    $inserted_program = $this->createStub(Project::class);

    $this->file_repository = $this->createStub(ProjectFileRepository::class);
    $this->file_repository->zip_dir = sys_get_temp_dir().'/catroweb_test_zips/';
    $this->screenshot_repository = $this->createStub(ScreenshotRepository::class);
    $this->extracted_file = $this->createStub(ExtractedCatrobatFile::class);
    $this->entity_manager = $this->createStub(EntityManager::class);
    $this->event_dispatcher = $this->createStub(EventDispatcherInterface::class);
    $this->request = $this->createStub(AddProjectRequest::class);
    $this->programBeforeInsertEvent = $this->createStub(ProjectBeforeInsertEvent::class);
    $this->programAfterInsertEvent = $this->createStub(ProjectAfterInsertEvent::class);

    // Configure stub/mock return values (using method() instead of expects()->method())
    $this->extracted_file->method('getName')->willReturn('TestProject');
    $this->extracted_file->method('getApplicationVersion')->willReturn('0.999');
    $this->extracted_file->method('getProjectXmlProperties')->willReturn(new \SimpleXMLElement('<empty></empty>'));
    $this->extracted_file->method('getDirHash')->willReturn('451f778e4bf3');

    fopen('/tmp/PhpUnitTest', 'w');
    $file = new File('/tmp/PhpUnitTest');
    $this->request->method('getProjectFile')->willReturn($file);
    $this->request->method('getUser')->willReturn($user);
    $this->request->method('getIp')->willReturn('127.0.0.1');
    $this->request->method('getLanguage')->willReturn('en');
    $this->request->method('getFlavor')->willReturn(Flavor::POCKETCODE);
    $file_extractor->method('extract')->willReturn($this->extracted_file);
    $inserted_program->method('getId')->willReturn('1');

    $this->programBeforeInsertEvent->method('isPropagationStopped')->willReturn(false);
  }

  /**
   * Helper to create a ProjectManager with custom mocks for testing behavior verification.
   *
   * @throws Exception
   */
  private function createProjectManagerWithMocks(
    ?ProjectFileRepository $file_repository = null,
    ?ScreenshotRepository $screenshot_repository = null,
    ?EntityManager $entity_manager = null,
    ?EventDispatcherInterface $event_dispatcher = null,
    ?ExtractedCatrobatFile $extracted_file = null,
    ?MalwareScanner $malware_scanner = null,
    ?ProjectRepository $program_repository = null,
    ?NotificationManager $notification_service = null,
    ?ProjectDeduplicationService $deduplication_service = null,
    string $extract_dir = '',
    ?Security $security = null,
    ?LockFactory $locks = null,
    ?ExampleRepository $example_repository = null,
  ): ProjectManager {
    $file_extractor = $this->createStub(CatrobatFileExtractor::class);
    $file_extractor->method('getExtractDir')->willReturn($extract_dir);
    $program_repository ??= $this->createStub(ProjectRepository::class);
    $tag_repository = $this->createStub(TagRepository::class);
    $featured_repository = $this->createStub(FeaturedRepository::class);
    $example_repository ??= $this->createStub(ExampleRepository::class);
    $logger = $this->createStub(LoggerInterface::class);
    $app_request = $this->createStub(RequestHelper::class);
    $extension_repository = $this->createStub(ExtensionRepository::class);
    $catrobat_file_sanitizer = $this->createStub(CatrobatFileSanitizer::class);
    $notification_service ??= $this->createStub(NotificationManager::class);
    $security ??= $this->createStub(Security::class);

    if (null === $malware_scanner) {
      $malware_scanner = $this->createStub(MalwareScanner::class);
      $malware_scanner->method('scanFile')->willReturn(MalwareScanResult::clean());
    }

    $this->createStub(User::class);
    $extracted = $extracted_file ?? $this->extracted_file;

    fopen('/tmp/PhpUnitTest', 'w');
    new File('/tmp/PhpUnitTest');
    $file_extractor->method('extract')->willReturn($extracted);

    return new ProjectManager(
      $file_extractor,
      $file_repository ?? $this->file_repository,
      $screenshot_repository ?? $this->screenshot_repository,
      $entity_manager ?? $this->entity_manager,
      $program_repository,
      $tag_repository,
      $featured_repository,
      $example_repository,
      $event_dispatcher ?? $this->event_dispatcher,
      $logger,
      $app_request,
      $extension_repository,
      $catrobat_file_sanitizer,
      $notification_service,
      $security,
      $malware_scanner,
      $deduplication_service ?? $this->createStub(ProjectDeduplicationService::class),
      $this->createStub(\App\Storage\Images\ImageVariantUrlBuilder::class),
      $locks ?? new LockFactory(new InMemoryStore()),
    );
  }

  public function testTheMaxVersionOfTheExampleCategoryIsNotPassedAsThePlatform(): void
  {
    $example = new ExampleProject();

    $example_repository = $this->createMock(ExampleRepository::class);
    $example_repository->expects($this->once())
      ->method('getExampleProjects')
      ->with(false, 'pocketcode', 10, 5, null, '0.999', null)
      ->willReturn([$example])
    ;

    $manager = $this->createProjectManagerWithMocks(example_repository: $example_repository);

    $this->assertSame([$example], $manager->getProjects('example', '0.999', 10, 5, 'pocketcode'));
  }

  public function testTheExampleListAndCountLeaveOutNotForKidsProjectsOfOthersForAMinor(): void
  {
    $minor = $this->createStub(User::class);
    $minor->method('isMinor')->willReturn(true);
    $minor->method('getId')->willReturn('minor-1');
    $security = $this->createStub(Security::class);
    $security->method('getUser')->willReturn($minor);

    $example_repository = $this->createMock(ExampleRepository::class);
    $example_repository->expects($this->once())
      ->method('getExampleProjects')
      ->with(false, 'pocketcode', 10, 0, null, '0.999', 'minor-1')
      ->willReturn([])
    ;
    $example_repository->expects($this->once())
      ->method('getExampleProjectsCount')
      ->with(false, 'pocketcode', '0.999', 'minor-1')
      ->willReturn(3)
    ;

    $manager = $this->createProjectManagerWithMocks(security: $security, example_repository: $example_repository);

    $this->assertSame([], $manager->getProjects('example', '0.999', 10, 0, 'pocketcode'));
    $this->assertSame(3, $manager->getProjectsCount('example', '0.999', 'pocketcode'));
  }

  public function testTheMinorFilterKeepsExampleProjectsAndHidesNotForKidsProjects(): void
  {
    $minor = $this->createStub(User::class);
    $minor->method('isMinor')->willReturn(true);
    $security = $this->createStub(Security::class);
    $security->method('getUser')->willReturn($minor);

    $example = new ExampleProject();
    $kids_project = new Project();
    $not_for_kids_project = (new Project())->setNotForKids(1);

    $manager = $this->createProjectManagerWithMocks(security: $security);

    $this->assertSame(
      [$example, $kids_project],
      $manager->filterNotSafeForMinors([$example, $kids_project, $not_for_kids_project])
    );
  }

  #[DataProvider('provideViewersOfProjects')]
  public function testWhatBelongsToAHiddenProjectIsOnlyForItsOwnerAndAdmins(string $viewer, bool $visible, bool $auto_hidden, bool $readable, bool $images_visible): void
  {
    $owner = new User();
    $project = new Project();
    $project->setUser($owner);
    $project->setVisible($visible);
    $project->setAutoHidden($auto_hidden);

    $repository = $this->createStub(ProjectRepository::class);
    $repository->method('find')->willReturnMap([['1', null, null, $project]]);
    $security = $this->createStub(Security::class);
    $security->method('getUser')->willReturn(match ($viewer) {
      'guest' => null,
      'owner' => $owner,
      default => new User(),
    });
    $security->method('isGranted')->willReturnCallback(static fn (string $role): bool => match ($viewer) {
      'admin' => 'ROLE_ADMIN' === $role,
      'approval admin' => 'ROLE_ADMIN_BLOCK_PROJECTS_APPROVE_ALL' === $role,
      'projects admin' => 'ROLE_ADMIN_BLOCK_PROJECTS_OVERVIEW_ALL' === $role,
      'featured admin' => 'ROLE_ADMIN_BLOCK_FEATURED_BANNERS_ALL' === $role,
      default => false,
    });
    $project_manager = $this->createProjectManagerWithMocks(program_repository: $repository, security: $security);

    $this->assertSame($readable ? $project : null, $project_manager->findProjectIfReadableByCurrentUser('1'));
    $this->assertSame($images_visible, $project_manager->areImagesVisibleToCurrentUser('1'));
    $this->assertNull($project_manager->findProjectIfReadableByCurrentUser('2'), 'no such project');
    $this->assertFalse($project_manager->areImagesVisibleToCurrentUser('2'), 'no such project');
  }

  /**
   * @return iterable<string, array{string, bool, bool, bool, bool}>
   */
  public static function provideViewersOfProjects(): iterable
  {
    // Viewer => may read what belongs to a hidden project, may see its images
    $viewers = [
      'guest' => [false, false],
      'other user' => [false, false],
      'featured admin' => [false, false],
      'approval admin' => [false, true],
      'projects admin' => [false, true],
      'owner' => [true, true],
      'admin' => [true, true],
    ];
    foreach ($viewers as $viewer => [$readable, $images_visible]) {
      yield $viewer.', deleted project' => [$viewer, false, false, $readable, $images_visible];
      yield $viewer.', hidden by moderation' => [$viewer, true, true, $readable, $images_visible];
      yield $viewer.', visible project' => [$viewer, true, false, true, true];
    }
  }

  /**
   * @throws ORMException
   * @throws Exception
   */
  public function testReturnsTheProgramAfterSuccessfullyAddingAProgram(): void
  {
    $func = static function (Project $project): Project {
      $project->setId('1');

      return $project;
    };

    $entity_manager = $this->createMock(EntityManager::class);
    $entity_manager->expects($this->atLeastOnce())->method('persist')->with($this->isInstanceOf(Project::class))
      ->willReturnCallback($func)
    ;
    $entity_manager->expects($this->atLeastOnce())->method('flush');
    $entity_manager->expects($this->atLeastOnce())->method('refresh')
      ->with($this->isInstanceOf(Project::class))
    ;

    $event_dispatcher = $this->createMock(EventDispatcherInterface::class);
    $event_dispatcher->expects($this->atLeastOnce())->method('dispatch')
      ->willReturn($this->programBeforeInsertEvent)
    ;

    $program_manager = $this->createProjectManagerWithMocks(
      entity_manager: $entity_manager,
      event_dispatcher: $event_dispatcher
    );

    $this->assertInstanceOf(Project::class, $program_manager->addProject($this->request));
  }

  /**
   * Deduplication reads this upload's private extraction: the shared extract dir can be swapped by a concurrent
   * request re-extracting the zip, which made it fail with "file does not exist".
   */
  public function testAssetsAreDeduplicatedFromThePrivateExtractionBeforeItMovesIntoPlace(): void
  {
    $root = sys_get_temp_dir().'/catroweb_dedup_order_'.uniqid().'/';
    $private = $root.'tmp-extraction/';
    mkdir($private.'images', 0o777, true);
    touch($private.'images/a.png');
    mkdir($root.'shared', 0o777, true);

    $extracted_file = $this->createStub(ExtractedCatrobatFile::class);
    $extracted_file->method('getName')->willReturn('TestProject');
    $extracted_file->method('getTags')->willReturn([]);
    $extracted_file->method('getProjectXmlProperties')->willReturn(new \SimpleXMLElement('<empty></empty>'));
    $extracted_file->method('getPath')->willReturn($private);

    $deduplication_service = $this->createMock(ProjectDeduplicationService::class);
    $deduplication_service->expects($this->once())->method('deduplicateProject')
      ->willReturnCallback(function (Project $project, string $dir) use ($private): void {
        $this->assertSame($private, $dir);
        $this->assertFileExists($dir.'images/a.png');
      })
    ;

    $entity_manager = $this->createStub(EntityManager::class);
    $entity_manager->method('persist')->willReturnCallback(static function (object $project): void {
      if ($project instanceof Project) {
        $project->setId('1');
      }
    });
    $event_dispatcher = $this->createStub(EventDispatcherInterface::class);
    $event_dispatcher->method('dispatch')->willReturn($this->programBeforeInsertEvent);

    try {
      $this->createProjectManagerWithMocks(
        entity_manager: $entity_manager,
        event_dispatcher: $event_dispatcher,
        extracted_file: $extracted_file,
        deduplication_service: $deduplication_service,
        extract_dir: $root.'shared/',
      )->addProject($this->request);

      $this->assertFileExists($root.'shared/1/images/a.png');
    } finally {
      new \Symfony\Component\Filesystem\Filesystem()->remove($root);
    }
  }

  #[DataProvider('provideNewUploadAndUpdate')]
  public function testAnUploadWhoseZipCannotBeStoredChangesNothing(bool $is_update): void
  {
    $old_project = new Project();
    $old_project->setId('1');
    $old_project->setName('TestProject');
    $old_project->setDescription('old description');
    $repository = $this->createStub(ProjectRepository::class);
    $repository->method('findBy')->willReturn($is_update ? [$old_project] : []);
    $committed = false;
    $entity_manager = $this->createStub(EntityManager::class);
    $entity_manager->method('persist')->willReturnCallback(static fn (Project $project) => $project->setId('1'));
    $entity_manager->method('commit')->willReturnCallback(static function () use (&$committed): void {
      $committed = true;
    });
    $event_dispatcher = $this->createStub(EventDispatcherInterface::class);
    $event_dispatcher->method('dispatch')->willReturn($this->programBeforeInsertEvent);

    $zip_dir = sys_get_temp_dir().'/catroweb_no_zip_'.uniqid();
    mkdir($zip_dir);
    $file_repository = new ProjectFileRepository($zip_dir.'/', $zip_dir.'/', new CatrobatFileCompressor());
    // A file in place of the directory: nothing can be stored there.
    rmdir($zip_dir);
    touch($zip_dir);

    try {
      $this->createProjectManagerWithMocks(
        file_repository: $file_repository,
        entity_manager: $entity_manager,
        event_dispatcher: $event_dispatcher,
        program_repository: $repository,
      )->addProject($this->request);
      $this->fail('The upload was accepted');
    } catch (IOException) {
      $this->assertFalse($committed, 'The project was saved without its files');
      $this->assertSame('old description', $old_project->getDescription());
    } finally {
      unlink($zip_dir);
    }
  }

  public static function provideNewUploadAndUpdate(): \Generator
  {
    yield 'new upload' => [false];
    yield 'update' => [true];
  }

  public function testARejectedUploadLeavesNoExtractionBehind(): void
  {
    $private = sys_get_temp_dir().'/catroweb_rejected_'.uniqid().'/';
    mkdir($private.'images', 0o777, true);
    touch($private.'images/a.png');

    $extracted_file = $this->createStub(ExtractedCatrobatFile::class);
    $extracted_file->method('getPath')->willReturn($private);
    $event_dispatcher = $this->createStub(EventDispatcherInterface::class);
    $event_dispatcher->method('dispatch')->willThrowException(new InvalidCatrobatFileException('errors.file.invalid', 505));

    try {
      $this->createProjectManagerWithMocks(event_dispatcher: $event_dispatcher, extracted_file: $extracted_file)->addProject($this->request);
      $this->fail('The upload was accepted');
    } catch (InvalidCatrobatFileException) {
      $this->assertDirectoryDoesNotExist($private);
    }
  }

  public function testAConvertedScratchProjectHasItsScratchIdFromTheFirstPersist(): void
  {
    $this->request->method('getScratchId')->willReturn(10128407);
    $scratch_ids = [];
    $entity_manager = $this->createStub(EntityManager::class);
    $entity_manager->method('persist')->willReturnCallback(static function (object $project) use (&$scratch_ids): void {
      if ($project instanceof Project) {
        $scratch_ids[] = $project->getScratchId();
        $project->setId('1');
      }
    });
    $event_dispatcher = $this->createStub(EventDispatcherInterface::class);
    $event_dispatcher->method('dispatch')->willReturn($this->programBeforeInsertEvent);

    $this->createProjectManagerWithMocks(entity_manager: $entity_manager, event_dispatcher: $event_dispatcher)->addProject($this->request);

    $this->assertNotEmpty($scratch_ids);
    $this->assertSame(10128407, $scratch_ids[0]);
  }

  #[DataProvider('uploadIpCases')]
  public function testUploadsWithoutAVisitorIpPreserveTheStoredAddress(bool $update, ?string $ip, string $expected): void
  {
    $existing = $update ? (new Project())->setUploadIp('192.0.2.1') : null;
    $repository = $this->createStub(ProjectRepository::class);
    $existing?->setName('TestProject');
    $repository->method('findBy')->willReturn(null === $existing ? [] : [$existing]);
    $entity_manager = $this->createStub(EntityManager::class);
    $entity_manager->method('persist')->willReturnCallback(static function (Project $project): void {
      $project->setId('1');
    });
    $event_dispatcher = $this->createStub(EventDispatcherInterface::class);
    $event_dispatcher->method('dispatch')->willReturn($this->programBeforeInsertEvent);
    $request = new AddProjectRequest(new User(), $this->request->getProjectFile(), $ip);

    $project = $this->createProjectManagerWithMocks(
      entity_manager: $entity_manager,
      event_dispatcher: $event_dispatcher,
      program_repository: $repository,
    )->addProject($request);

    $this->assertInstanceOf(Project::class, $project);
    $this->assertSame($expected, $project->getUploadIp());
  }

  /** @return iterable<string, array{bool, ?string, string}> */
  public static function uploadIpCases(): iterable
  {
    yield 'new background import has no address' => [false, null, ''];
    yield 'background update preserves original address' => [true, null, '192.0.2.1'];
    yield 'visitor upload records its new address' => [true, '198.51.100.2', '198.51.100.2'];
  }

  public function testARestoreKeepsTheUploadDateAndTellsNoFollower(): void
  {
    $owner = new User();
    $owner->addFollower(new User());
    $existing = (new Project())->setUser($owner)->setUploadedAt(new \DateTime('2025-12-22 10:58:18'));
    $repository = $this->createStub(ProjectRepository::class);
    $existing->setName('TestProject');
    $repository->method('findBy')->willReturn([$existing]);
    $entity_manager = $this->createStub(EntityManager::class);
    $entity_manager->method('persist')->willReturnCallback(static function (Project $project): void {
      $project->setId('1');
    });
    $event_dispatcher = $this->createStub(EventDispatcherInterface::class);
    $event_dispatcher->method('dispatch')->willReturn($this->programBeforeInsertEvent);
    $notification_service = $this->createMock(NotificationManager::class);
    $notification_service->expects($this->never())->method('queueNewProjectNotifications');

    $project = $this->createProjectManagerWithMocks(
      entity_manager: $entity_manager,
      event_dispatcher: $event_dispatcher,
      program_repository: $repository,
      notification_service: $notification_service,
    )->addProject(new AddProjectRequest($owner, $this->request->getProjectFile(), restore: true));

    $this->assertInstanceOf(Project::class, $project);
    $this->assertSame('2025-12-22 10:58:18', $project->getUploadedAt()->format('Y-m-d H:i:s'));
  }

  /**
   * @throws ORMException
   * @throws Exception
   */
  public function testSavesTheProgramToTheFileRepositoryIfTheUploadSucceeded(): void
  {
    $entity_manager = $this->createMock(EntityManager::class);
    $entity_manager->expects($this->atLeastOnce())->method('persist')
      ->willReturnCallback(static function (Project $project): Project {
        $project->setId('1');

        return $project;
      })
    ;
    $entity_manager->expects($this->atLeastOnce())->method('flush');
    $entity_manager->expects($this->atLeastOnce())->method('refresh')->with($this->isInstanceOf(Project::class));

    fopen('/tmp/PhpUnitTest', 'w');
    $file = new File('/tmp/PhpUnitTest');

    $file_repository = $this->createMock(ProjectFileRepository::class);
    $file_repository->zip_dir = sys_get_temp_dir().'/catroweb_test_zips/';
    $file_repository->expects($this->once())->method('stageProjectZipFile')->with($file)->willReturn('/tmp/staged-zip');
    $file_repository->expects($this->once())->method('publishStagedZipFile')->with('/tmp/staged-zip', '1');

    $event_dispatcher = $this->createMock(EventDispatcherInterface::class);
    $event_dispatcher->expects($this->atLeastOnce())->method('dispatch')->willReturn($this->programBeforeInsertEvent);

    $program_manager = $this->createProjectManagerWithMocks(
      file_repository: $file_repository,
      entity_manager: $entity_manager,
      event_dispatcher: $event_dispatcher
    );

    $program_manager->addProject($this->request);
  }

  /**
   * @throws ORMException
   * @throws Exception
   */
  public function testSavesTheScreenshotsToTheScreenshotRepository(): void
  {
    $extracted_file = $this->createMock(ExtractedCatrobatFile::class);
    $extracted_file->method('getName')->willReturn('TestProject');
    $extracted_file->method('getApplicationVersion')->willReturn('0.999');
    $extracted_file->method('getProjectXmlProperties')->willReturn(new \SimpleXMLElement('<empty></empty>'));
    $extracted_file->method('getDirHash')->willReturn('451f778e4bf3');
    $extracted_file->expects($this->atLeastOnce())->method('getScreenshotPath')->willReturn('./path/to/screenshot');
    $extracted_file->expects($this->atLeastOnce())->method('getDescription')->willReturn('');
    $extracted_file->expects($this->atLeastOnce())->method('getLanguageVersion')->willReturn('');
    $extracted_file->expects($this->atLeastOnce())->method('getTags')->willReturn([]);
    $extracted_file->expects($this->atLeastOnce())->method('isDebugBuild')->willReturn(false);

    $entity_manager = $this->createMock(EntityManager::class);
    $entity_manager->expects($this->atLeastOnce())->method('persist')
      ->willReturnCallback(static function (Project $project): Project {
        $project->setId('1');

        return $project;
      })
    ;
    $entity_manager->expects($this->atLeastOnce())->method('flush');
    $entity_manager->expects($this->atLeastOnce())
      ->method('refresh')->with($this->isInstanceOf(Project::class))
    ;

    $screenshot_repository = $this->createMock(ScreenshotRepository::class);
    $screenshot_repository->expects($this->atLeastOnce())
      ->method('saveProjectAssetsTemp')->with('./path/to/screenshot', 1)
    ;
    $screenshot_repository->expects($this->atLeastOnce())
      ->method('makeTempProjectAssetsPerm')->with(1)
    ;

    $event_dispatcher = $this->createMock(EventDispatcherInterface::class);
    $event_dispatcher->expects($this->atLeastOnce())->method('dispatch')->willReturn($this->programBeforeInsertEvent);

    $program_manager = $this->createProjectManagerWithMocks(
      screenshot_repository: $screenshot_repository,
      entity_manager: $entity_manager,
      event_dispatcher: $event_dispatcher,
      extracted_file: $extracted_file
    );

    $program_manager->addProject($this->request);
  }

  /**
   * @throws ORMException
   * @throws Exception
   */
  #[DataProvider('provideScreenshotFailures')]
  public function testAFailedScreenshotRollsBackOnlyThisUpload(bool $is_update): void
  {
    $extracted_file = $this->createStub(ExtractedCatrobatFile::class);
    $extracted_file->method('getName')->willReturn('TestProject');
    $extracted_file->method('getTags')->willReturn([]);
    $extracted_file->method('getScreenshotPath')->willReturn('./path/to/screenshot');

    $old_project = new Project();
    $old_project->setId('1');
    $old_project->setName('TestProject');
    $program_repository = $this->createStub(ProjectRepository::class);
    $program_repository->method('findBy')->willReturn($is_update ? [$old_project] : []);

    $entity_manager = $this->createMock(EntityManager::class);
    $entity_manager->method('persist')->willReturnCallback(static fn (Project $project) => $project->setId('1'));
    $connection = $this->createStub(Connection::class);
    $connection->method('isTransactionActive')->willReturn(true);
    $entity_manager->method('getConnection')->willReturn($connection);
    $entity_manager->method('isOpen')->willReturn(true);
    $entity_manager->expects($this->once())->method('beginTransaction');
    $entity_manager->expects($this->once())->method('rollback');
    $entity_manager->expects($this->never())->method('commit');
    $entity_manager->expects($this->never())->method('remove');
    $entity_manager->expects($this->once())->method('clear');

    $screenshot_repository = $this->createMock(ScreenshotRepository::class);
    $screenshot_repository->method('makeTempProjectAssetsPerm')->willThrowException(new \RuntimeException('disk full'));
    $screenshot_repository->expects($is_update ? $this->never() : $this->once())->method('deleteScreenshot')->with('1');

    $event_dispatcher = $this->createStub(EventDispatcherInterface::class);
    $event_dispatcher->method('dispatch')->willReturn($this->programBeforeInsertEvent);

    $file_repository = $this->createMock(ProjectFileRepository::class);
    $staged_zip = (string) tempnam(sys_get_temp_dir(), 'staged');
    $file_repository->expects($this->once())->method('stageProjectZipFile')->willReturn($staged_zip);
    $file_repository->expects($this->never())->method('publishStagedZipFile');

    $result = $this->createProjectManagerWithMocks(
      file_repository: $file_repository,
      screenshot_repository: $screenshot_repository,
      entity_manager: $entity_manager,
      event_dispatcher: $event_dispatcher,
      extracted_file: $extracted_file,
      program_repository: $program_repository,
    )->addProject($this->request);

    $this->assertNull($result);
    $this->assertFileDoesNotExist($staged_zip);
  }

  public static function provideScreenshotFailures(): \Generator
  {
    yield 'update' => [true];
    yield 'new upload' => [false];
  }

  /**
   * @throws ORMException
   * @throws Exception
   */
  public function testFiresAnEventBeforeInsertingAProgram(): void
  {
    $func = static function (Project $project): Project {
      $project->setId('1');

      return $project;
    };

    $entity_manager = $this->createMock(EntityManager::class);
    $entity_manager->expects($this->atLeastOnce())->method('persist')
      ->willReturnCallback($func)
    ;
    $entity_manager->expects($this->atLeastOnce())->method('flush');
    $entity_manager->expects($this->atLeastOnce())->method('refresh')
      ->with($this->isInstanceOf(Project::class))
    ;

    $event_dispatcher = $this->createMock(EventDispatcherInterface::class);
    $event_dispatcher->expects($this->atLeastOnce())->method('dispatch')
      ->willReturn($this->programBeforeInsertEvent)
    ;

    $program_manager = $this->createProjectManagerWithMocks(
      entity_manager: $entity_manager,
      event_dispatcher: $event_dispatcher
    );

    $this->assertInstanceOf(Project::class, $program_manager->addProject($this->request));
  }

  /**
   * @throws ORMException
   * @throws Exception
   */
  public function testFiresAnEventWhenTheProgramIsInvalid(): void
  {
    $validation_exception = new InvalidCatrobatFileException('500', 500);

    $this->expectException(InvalidCatrobatFileException::class);

    $event_dispatcher = $this->createMock(EventDispatcherInterface::class);
    $event_dispatcher
      ->expects($this->atLeastOnce())
      ->method('dispatch')
      ->will($this->throwException($validation_exception))
    ;

    $program_manager = $this->createProjectManagerWithMocks(
      event_dispatcher: $event_dispatcher
    );

    $program_manager->addProject($this->request);
  }

  /**
   * @throws ORMException
   * @throws Exception
   */
  public function testRejectsUploadWhenMalwareDetected(): void
  {
    $malware_scanner = $this->createStub(MalwareScanner::class);
    $malware_scanner->method('scanFile')->willReturn(MalwareScanResult::infected('Win.Test.EICAR_HDB-1'));

    $this->expectException(InvalidCatrobatFileException::class);
    $this->expectExceptionMessage('errors.file.malware');

    $program_manager = $this->createProjectManagerWithMocks(
      malware_scanner: $malware_scanner,
    );

    $program_manager->addProject($this->request);
  }

  /**
   * @throws ORMException
   * @throws Exception
   */
  public function testRejectsUploadAsAServerFaultWhenMalwareScanErrors(): void
  {
    $malware_scanner = $this->createStub(MalwareScanner::class);
    $malware_scanner->method('scanFile')->willReturn(MalwareScanResult::error('ClamAV unavailable'));

    $this->expectException(MalwareScanUnavailableException::class);

    $program_manager = $this->createProjectManagerWithMocks(
      malware_scanner: $malware_scanner,
    );

    $program_manager->addProject($this->request);
  }

  /**
   * @throws ORMException
   * @throws Exception
   */
  public function testAllowsUploadWhenMalwareScanSkipped(): void
  {
    $func = static function (Project $project): Project {
      $project->setId('1');

      return $project;
    };

    $entity_manager = $this->createMock(EntityManager::class);
    $entity_manager->expects($this->atLeastOnce())->method('persist')->with($this->isInstanceOf(Project::class))
      ->willReturnCallback($func)
    ;
    $entity_manager->expects($this->atLeastOnce())->method('flush');
    $entity_manager->expects($this->atLeastOnce())->method('refresh')
      ->with($this->isInstanceOf(Project::class))
    ;

    $event_dispatcher = $this->createMock(EventDispatcherInterface::class);
    $event_dispatcher->expects($this->atLeastOnce())->method('dispatch')
      ->willReturn($this->programBeforeInsertEvent)
    ;

    $malware_scanner = $this->createStub(MalwareScanner::class);
    $malware_scanner->method('scanFile')->willReturn(MalwareScanResult::skipped('Scanning disabled'));

    $program_manager = $this->createProjectManagerWithMocks(
      entity_manager: $entity_manager,
      event_dispatcher: $event_dispatcher,
      malware_scanner: $malware_scanner,
    );

    $this->assertInstanceOf(Project::class, $program_manager->addProject($this->request));
  }

  /**
   * @throws Exception
   * @throws ORMException
   */
  public function testFiresAnEventWhenTheProgramIsStored(): void
  {
    $entity_manager = $this->createMock(EntityManager::class);
    $entity_manager->expects($this->atLeastOnce())->method('persist')
      ->willReturnCallback(static function (Project $project): Project {
        $project->setId('1');

        return $project;
      })
    ;
    $entity_manager->expects($this->atLeastOnce())->method('flush');
    $entity_manager->expects($this->atLeastOnce())->method('refresh')
      ->with($this->isInstanceOf(Project::class))
    ;

    $event_dispatcher = $this->createMock(EventDispatcherInterface::class);
    $event_dispatcher->expects($this->atLeastOnce())->method('dispatch')
      ->willReturn(
        $this->programBeforeInsertEvent,
        $this->createStub(ProjectBeforePersistEvent::class),
        $this->programAfterInsertEvent,
        $this->createStub(ProjectFilesStoredEvent::class),
      )
    ;

    $program_manager = $this->createProjectManagerWithMocks(
      entity_manager: $entity_manager,
      event_dispatcher: $event_dispatcher
    );

    $this->assertInstanceOf(Project::class, $program_manager->addProject($this->request));
  }

  public function testDispatchesProjectFilesStoredEventAfterExtractedFilesAreMoved(): void
  {
    $base_dir = sys_get_temp_dir().'/pm-files-stored-'.bin2hex(random_bytes(4));
    $extract_dir = $base_dir.'/extract/';
    $upload_dir = $base_dir.'/upload/';
    mkdir($extract_dir, 0o777, true);
    mkdir($upload_dir, 0o777, true);
    file_put_contents($upload_dir.'code.xml', '<program><header><programName>New</programName></header></program>');

    try {
      $extracted_file = $this->createStub(ExtractedCatrobatFile::class);
      $extracted_file->method('getName')->willReturn('New');
      $extracted_file->method('getDescription')->willReturn('');
      $extracted_file->method('getPath')->willReturn($upload_dir);
      $extracted_file->method('getLanguageVersion')->willReturn('1.0');
      $extracted_file->method('getApplicationVersion')->willReturn('1.0');

      $query = $this->createStub(\Doctrine\ORM\Query::class);
      $qb = $this->createStub(\Doctrine\ORM\QueryBuilder::class);
      $qb->method('update')->willReturnSelf();
      $qb->method('set')->willReturnSelf();
      $qb->method('where')->willReturnSelf();
      $qb->method('setParameter')->willReturnSelf();
      $qb->method('getQuery')->willReturn($query);

      $entity_manager = $this->createStub(EntityManager::class);
      $entity_manager->method('persist')->willReturnCallback(static function (Project $project): void {
        $project->setId('proj-1');
      });
      $entity_manager->method('createQueryBuilder')->willReturn($qb);

      $saw_code_xml = false;
      $event_dispatcher = $this->createMock(EventDispatcherInterface::class);
      $event_dispatcher->expects($this->atLeastOnce())
        ->method('dispatch')
        ->willReturnCallback(static function (object $event) use ($extract_dir, &$saw_code_xml): object {
          if ($event instanceof ProjectFilesStoredEvent) {
            $saw_code_xml = is_file($extract_dir.'proj-1/code.xml');
          }

          return $event;
        })
      ;

      $program_manager = $this->createProjectManagerWithMocks(
        entity_manager: $entity_manager,
        event_dispatcher: $event_dispatcher,
        extracted_file: $extracted_file,
        extract_dir: $extract_dir,
      );

      $program_manager->addProject($this->request);

      $this->assertTrue($saw_code_xml, 'code.xml must already be in the extracted project dir when ProjectFilesStoredEvent is dispatched');
    } finally {
      (new \Symfony\Component\Filesystem\Filesystem())->remove($base_dir);
    }
  }

  public function testAddProjectAcquiresSharedProjectZipLockAroundZipReplacement(): void
  {
    /** @var \ArrayObject<int, string> $events */
    $events = new \ArrayObject();
    $locks = new LockFactory(new class($events) extends InMemoryStore {
      /** @param \ArrayObject<int, string> $events */
      public function __construct(private readonly \ArrayObject $events)
      {
      }

      #[\Override]
      public function save(Key $key): void
      {
        $this->events->append('lock:'.(string) $key);
        parent::save($key);
      }

      #[\Override]
      public function delete(Key $key): void
      {
        $this->events->append('unlock:'.(string) $key);
        parent::delete($key);
      }
    });

    $entity_manager = $this->createStub(EntityManager::class);
    $entity_manager->method('persist')->willReturnCallback(static function (Project $project): void {
      $project->setId('1');
    });

    $file_repository = $this->createMock(ProjectFileRepository::class);
    $file_repository->zip_dir = sys_get_temp_dir().'/';
    $file_repository->expects($this->once())
      ->method('stageProjectZipFile')
      ->willReturnCallback(static function () use ($events): string {
        $events->append('stage_zip');

        return '/tmp/staged-zip';
      })
    ;
    $file_repository->expects($this->once())
      ->method('publishStagedZipFile')
      ->with('/tmp/staged-zip', '1')
      ->willReturnCallback(static function () use ($events): void {
        $events->append('publish_zip');
      })
    ;

    $event_dispatcher = $this->createStub(EventDispatcherInterface::class);
    $event_dispatcher->method('dispatch')->willReturnCallback(
      fn (object $event): object => $event instanceof ProjectBeforeInsertEvent ? $this->programBeforeInsertEvent : $event
    );

    $program_manager = $this->createProjectManagerWithMocks(
      file_repository: $file_repository,
      entity_manager: $entity_manager,
      event_dispatcher: $event_dispatcher,
      locks: $locks,
    );

    $this->assertInstanceOf(Project::class, $program_manager->addProject($this->request));
    $lock_name = ProjectZipReconstructor::lockName('1');
    $this->assertSame(['stage_zip', 'lock:'.$lock_name, 'publish_zip', 'unlock:'.$lock_name], $events->getArrayCopy());
  }
}
