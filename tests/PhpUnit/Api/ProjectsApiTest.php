<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\Exceptions\ApiErrorResponse;
use App\Api\ProjectsApi;
use App\Api\Services\AuthenticationManager;
use App\Api\Services\Projects\ProjectsApiFacade;
use App\Api\Services\Projects\ProjectsApiLoader;
use App\Api\Services\Projects\ProjectsApiProcessor;
use App\Api\Services\Projects\ProjectsRequestValidator;
use App\Api\Services\Projects\ProjectsResponseManager;
use App\Api\Services\Reactions\ReactionsApiFacade;
use App\Api\Services\ValidationWrapper;
use App\DB\Entity\Flavor;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\System\BackgroundJobRepository;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use App\Project\CatrobatFile\ExtractedFileRepository;
use App\Project\CatrobatFile\InvalidCatrobatFileException;
use App\Project\CatrobatFile\ProjectFileRepository;
use App\Project\CodeView\CodeTreeBuilder;
use App\Project\ProjectManager;
use App\Project\Remix\RemixManager;
use App\Project\Scratch\ScratchManager;
use App\Project\Upload\ResumableUpload;
use App\Project\Upload\ResumableUploadStore;
use App\Storage\ScreenshotRepository;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use OpenAPI\Server\Model\ErrorResponse;
use OpenAPI\Server\Model\ProjectResponse;
use OpenAPI\Server\Model\ProjectsListResponse;
use OpenAPI\Server\Model\ProjectUploadSessionRequest;
use OpenAPI\Server\Model\ProjectUploadSessionResponse;
use OpenAPI\Server\Model\UpdateProjectRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Tests\PhpUnit\System\BackgroundJob\RecordingMessageBus;

/**
 * @internal
 */
#[CoversClass(ProjectsApi::class)]
final class ProjectsApiTest extends KernelTestCase
{
  protected ProjectsApi $object;

  private RequestStack $request_stack;

  protected Stub&ProjectsApiFacade $facade;

  protected Stub&ReactionsApiFacade $reactions_facade;

  protected mixed $full_validator;

  protected mixed $full_response_manager;

  private ?string $upload_root = null;

  #[\Override]
  protected function tearDown(): void
  {
    if (null !== $this->upload_root) {
      new Filesystem()->remove($this->upload_root);
    }

    // completing an upload calls set_time_limit(), which would stay for the coverage report
    set_time_limit(0);

    parent::tearDown();
  }

  /**
   * @throws \ReflectionException
   * @throws Exception
   */
  #[\Override]
  protected function setUp(): void
  {
    $this->facade = $this->createStub(ProjectsApiFacade::class);
    $this->reactions_facade = $this->createStub(ReactionsApiFacade::class);
    $this->request_stack = new RequestStack();
    $this->object = new ProjectsApi(
      $this->facade,
      $this->reactions_facade,
      $this->createStub(CodeTreeBuilder::class),
      $this->createStub(RemixManager::class),
      $this->createStub(ScreenshotRepository::class),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_upload_daily'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_reaction_burst'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_download_burst'),
      $this->request_stack,
      new \Psr\Log\NullLogger(),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_open_burst'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_convert_burst'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_convert_daily'),
      $this->createStub(ScratchManager::class),
      $this->createStub(ResumableUploadStore::class),
    );

    ProjectsApiTest::bootKernel();
    $this->full_validator = ProjectsApiTest::getContainer()->get(ProjectsRequestValidator::class);
    $this->full_response_manager = ProjectsApiTest::getContainer()->get(ProjectsResponseManager::class);
  }

  /**
   * @return array{ProjectsApi, ResumableUploadStore, ResumableUpload}
   */
  private function resumableUploadWhoseProcessingThrows(\Exception $exception, int $expected_attempts): array
  {
    $root = sys_get_temp_dir().'/projects-api-upload-'.bin2hex(random_bytes(4));
    $this->upload_root = $root;
    $store = new ResumableUploadStore($root, 1000);
    $upload = $store->start($this->uploader(), 3, null, 'pocketcode', false, null);
    $chunk = (string) tempnam(sys_get_temp_dir(), 'chunk');
    file_put_contents($chunk, 'abc');
    $store->storeChunk($upload, 0, new File($chunk), md5('abc'));

    $authentication = $this->createStub(AuthenticationManager::class);
    $authentication->method('getAuthenticatedUser')->willReturn($this->uploader());
    $processor = $this->createMock(ProjectsApiProcessor::class);
    $processor->expects($this->exactly($expected_attempts))->method('addProject')->willThrowException($exception);
    $response_manager = $this->createStub(ProjectsResponseManager::class);
    $response_manager->method('sanitizeLocale')->willReturn('en');
    $response_manager->method('createUploadValidationErrorResponse')->willReturn(ApiErrorResponse::createModel(422, 'validation_error', 'Invalid file'));
    $response_manager->method('createUploadErrorResponse')->willReturn(ApiErrorResponse::createModel(422, 'validation_error', 'Could not create'));
    $facade = $this->createStub(ProjectsApiFacade::class);
    $facade->method('getAuthenticationManager')->willReturn($authentication);
    $facade->method('getProcessor')->willReturn($processor);
    $facade->method('getResponseManager')->willReturn($response_manager);

    $api = new ProjectsApi(
      $facade,
      $this->reactions_facade,
      $this->createStub(CodeTreeBuilder::class),
      $this->createStub(RemixManager::class),
      $this->createStub(ScreenshotRepository::class),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_upload_daily_resumable'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_reaction_burst_resumable'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_download_burst_resumable'),
      new RequestStack(),
      new \Psr\Log\NullLogger(),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_open_burst_resumable'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_convert_burst_resumable'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_convert_daily_resumable'),
      $this->createStub(ScratchManager::class),
      $store,
    );

    return [$api, $store, $upload];
  }

  private function completeUpload(ProjectsApi $api, string $id): int
  {
    $response_code = 0;
    $response_headers = [];
    $api->projectsUploadsIdCompletePost($id, null, $response_code, $response_headers);

    return $response_code;
  }

  private function uploader(): User
  {
    $user = new User();
    $user->setId('uploader');

    return $user;
  }

  private function createNoLimitRateLimiterFactory(string $id): RateLimiterFactory
  {
    return new RateLimiterFactory(
      [
        'id' => $id,
        'policy' => 'no_limit',
      ],
      new InMemoryStorage(),
    );
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testProjectsIdGetNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(ProjectsApiLoader::class);
    $loader->method('findProjectIfVisibleToCurrentUser')->willReturn(null);
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->object->projectsIdGet('id', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsIdGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(ProjectsApiLoader::class);
    $loader->method('findProjectIfVisibleToCurrentUser')->willReturn($this->createStub(Project::class));
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->object->projectsIdGet('id', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(ProjectResponse::class, $response);
  }

  /**
   * @throws Exception
   */
  private function createPassthroughTextSanitizer(): TextSanitizer
  {
    $stub = $this->createStub(TextSanitizer::class);
    $stub->method('sanitize')->willReturnArgument(0);
    $stub->method('sanitizeWithLocale')->willReturnArgument(0);

    return $stub;
  }

  private function projectsIdPatch_setLoaderAndAuthManager(MockObject|Project|null $project = null, MockObject|User|null $user = null): void
  {
    if (is_null($user)) {
      $user = $this->createStub(User::class);
    }

    if (is_null($project)) {
      $project = $this->createStub(Project::class);
      $project->method('getUser')->willReturn($user);
    }

    $this->projectsIdPatch_setLoader($project);
    $this->projectsIdPatch_setAuthManager($user);
  }

  /**
   * @throws Exception
   */
  private function projectsIdPatch_setLoader(MockObject|Project|null $project): void
  {
    $loader = $this->createStub(ProjectsApiLoader::class);
    $loader->method('findProjectIfVisibleToCurrentUser')->willReturn($project);
    $this->facade->method('getLoader')->willReturn($loader);
  }

  /**
   * @throws Exception
   */
  private function projectsIdPatch_setAuthManager(MockObject|User|null $user): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdPut(): void
  {
    $response_code = 200;
    $response_headers = [];

    $project = new Project();
    $user = new User();
    $project->setId('id');
    $project->setName('Old name');
    $project->setDescription('Old description');
    $project->setCredits('Old credits');
    $project->setPrivate(false);
    $project->setUser($user);

    $this->projectsIdPatch_setLoaderAndAuthManager($project, $user);

    $extracted_file_repository = $this->createStub(ExtractedFileRepository::class);
    $extracted_file_repository->method('loadProjectExtractedFile')->willReturn(null);
    $processor = new ProjectsApiProcessor(
      $this->createStub(ProjectManager::class),
      $this->createStub(EntityManagerInterface::class),
      $extracted_file_repository,
      $this->createStub(ProjectFileRepository::class),
      $this->createStub(ScreenshotRepository::class),
      $this->createPassthroughTextSanitizer(),
      $this->createStub(BackgroundJobRepository::class),
      new RecordingMessageBus(),
      $this->createStub(AutoModerationService::class),
    );
    $this->facade->method('getProcessor')->willReturn($processor);

    $this->facade->method('getRequestValidator')->willReturn($this->full_validator);

    $update_project_request = $this->createStub(UpdateProjectRequest::class);

    $project_name = 'My special 🐼 project!';
    $project_description = 'Integer lobortis lacus efficitur arcu blandit hendrerit. In hac habitasse platea accumsan.';
    $project_credits = 'THANKS :) Sed ut ligula lectus. Integer dui augue.';

    $update_project_request->method('getName')->willReturn($project_name);
    $update_project_request->method('getDescription')->willReturn($project_description);
    $update_project_request->method('getCredits')->willReturn($project_credits);
    $update_project_request->method('isPrivate')->willReturn(true);

    $response = $this->object->projectsIdPatch('id', $update_project_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NO_CONTENT, $response_code);
    $this->assertNull($response);
    $this->assertSame($project_name, $project->getName(), 'Project name not changed');
    $this->assertSame($project_description, $project->getDescription(), 'Project description not changed');
    $this->assertSame($project_credits, $project->getCredits(), 'Project credits not changed');
    $this->assertTrue($project->getPrivate(), 'Project not set to private');
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdPutNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->projectsIdPatch_setLoader(null);

    $update_project_request = $this->createStub(UpdateProjectRequest::class);

    $response = $this->object->projectsIdPatch('id', $update_project_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdPutUnauthorized(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->projectsIdPatch_setLoader($this->createStub(Project::class));
    $this->projectsIdPatch_setAuthManager(null);

    $update_project_request = $this->createStub(UpdateProjectRequest::class);

    $response = $this->object->projectsIdPatch('id', $update_project_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdPutForbidden(): void
  {
    $response_code = 200;
    $response_headers = [];

    $project = new Project();
    $user = new User();
    $user->setId('user1');

    $wrong_user = new User();
    $wrong_user->setId('user2');

    $project->setUser($wrong_user);

    $this->projectsIdPatch_setLoaderAndAuthManager($project, $user);

    $update_project_request = $this->createStub(UpdateProjectRequest::class);

    $response = $this->object->projectsIdPatch('id', $update_project_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdPutForbiddenWhenProjectHasNoOwner(): void
  {
    $response_code = 200;
    $response_headers = [];

    $project = $this->createStub(Project::class);
    $project->method('getUser')->willReturn(null);

    $user = new User();
    $user->setId('user1');

    $this->projectsIdPatch_setLoaderAndAuthManager($project, $user);

    $update_project_request = $this->createStub(UpdateProjectRequest::class);

    $response = $this->object->projectsIdPatch('id', $update_project_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdPutValidationError(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->projectsIdPatch_setLoaderAndAuthManager();

    $this->facade->method('getRequestValidator')->willReturn($this->full_validator);

    $update_project_request = $this->createStub(UpdateProjectRequest::class);

    $project_name = '';
    $project_description = str_pad('a', 10_001, 'a');
    $project_credits = str_pad('a', 3_001, 'a');
    $project_screenshot = 'data:image/nonsense;base64,deadBEEF===';

    $update_project_request->method('getName')->willReturn($project_name);
    $update_project_request->method('getDescription')->willReturn($project_description);
    $update_project_request->method('getCredits')->willReturn($project_credits);
    $update_project_request->method('getScreenshot')->willReturn($project_screenshot);

    $response = $this->object->projectsIdPatch('id', $update_project_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertInstanceOf(ErrorResponse::class, $response);
    $error = $response->getError();
    $this->assertNotNull($error);
    $this->assertSame(422, $error->getCode());
    $this->assertSame('validation_error', $error->getType());
    $details = $error->getDetails();
    $this->assertNotNull($details);
    $detail_map = [];
    foreach ($details as $detail) {
      $detail_map[$detail->getField()] = $detail->getMessage();
    }
    $this->assertArrayHasKey('name', $detail_map, 'Name should be in details');
    $this->assertStringContainsString('empty', (string) $detail_map['name'], 'Name Validation failed');
    $this->assertArrayHasKey('description', $detail_map, 'Description should be in details');
    $this->assertStringContainsString('long', (string) $detail_map['description'], 'Description Validation failed');
    $this->assertArrayHasKey('credits', $detail_map, 'Credits should be in details');
    $this->assertStringContainsString('long', (string) $detail_map['credits'], 'Credits Validation failed');
    $this->assertArrayHasKey('screenshot', $detail_map, 'Screenshot should be in details');
    $this->assertStringContainsString('invalid', (string) $detail_map['screenshot'], 'Screenshot Validation failed');
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdPutSaveXMLError(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->projectsIdPatch_setLoaderAndAuthManager();

    $extracted_file_repository = $this->createStub(ExtractedFileRepository::class);
    $extracted_file = $this->createStub(ExtractedCatrobatFile::class);
    $extracted_file_repository->method('loadProjectExtractedFile')->willReturn($extracted_file);
    $extracted_file_repository->method('saveProjectExtractedFile')->willThrowException(new \Exception(''));

    $processor = new ProjectsApiProcessor(
      $this->createStub(ProjectManager::class),
      $this->createStub(EntityManagerInterface::class),
      $extracted_file_repository,
      $this->createStub(ProjectFileRepository::class),
      $this->createStub(ScreenshotRepository::class),
      $this->createPassthroughTextSanitizer(),
      $this->createStub(BackgroundJobRepository::class),
      new RecordingMessageBus(),
      $this->createStub(AutoModerationService::class),
    );
    $this->facade->method('getProcessor')->willReturn($processor);

    $validator = $this->createStub(ProjectsRequestValidator::class);
    $validation_wrapper = $this->createStub(ValidationWrapper::class);
    $validation_wrapper->method('hasError')->willReturn(false);
    $validator->method('validateUpdateRequest')->willReturn($validation_wrapper);

    $this->facade->method('getRequestValidator')->willReturn($validator);
    $this->facade->method('getResponseManager')->willReturn($this->full_response_manager);

    $update_project_request = $this->createStub(UpdateProjectRequest::class);

    $update_project_request->method('getName')->willReturn('New name');

    $response = $this->object->projectsIdPatch('id', $update_project_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response_code);
    $this->assertInstanceOf(ErrorResponse::class, $response);
    $error = $response->getError();
    $this->assertNotNull($error);
    $this->assertSame(500, $error->getCode());
    $this->assertSame('internal_error', $error->getType());
    $this->assertNotEmpty($error->getMessage());
    $this->assertStringContainsString('Failed saving', (string) $error->getMessage());
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsFeaturedGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(ProjectsApiLoader::class);
    $loader->method('getFeaturedProjects')->willReturn([]);
    $this->facade->method('getLoader')->willReturn($loader);

    $this->object->projectsFeaturedGet('', '', 20, null, '', '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  /** @throws \Exception */
  #[Group('unit')]
  public function testProjectsGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->object->projectsGet('en', 'category', '', 20, null, '', '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  /**
   * A minor's lists drop not-for-kids projects, so they must neither come from nor go into the
   * cache that every other viewer shares.
   *
   * @throws Exception
   */
  #[Group('unit')]
  public function testMinorsBypassTheSharedListCache(): void
  {
    $this->useViewer(isMinor: true);
    $response_manager = $this->createMock(ProjectsResponseManager::class);
    $response_manager->expects($this->never())->method('getCachedResponse');
    $response_manager->expects($this->never())->method('cacheResponse');
    $response_manager->method('createProjectsListResponse')->willReturn(new ProjectsListResponse());
    $this->facade->method('getResponseManager')->willReturn($response_manager);
    $this->facade->method('getLoader')->willReturn($this->createStub(ProjectsApiLoader::class));

    $response_code = 0;
    $response_headers = [];
    $this->object->projectsGet('en', 'popular', '', 20, null, 'id,name', 'pocketcode', $response_code, $response_headers);
    $this->object->projectsGet('en', 'most_viewed', '', 20, null, 'id,name', 'pocketcode', $response_code, $response_headers);
    $this->object->projectsCategoriesGet('', 'pocketcode', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testSharedListCacheKeyIncludesTheRequestedAttributes(): void
  {
    $this->useViewer(isMinor: false);
    $keys = [];
    $response_manager = $this->createMock(ProjectsResponseManager::class);
    $response_manager->expects($this->exactly(4))->method('getCachedResponse')
      ->willReturnCallback(static function (string $key) use (&$keys): null {
        $keys[] = $key;

        return null;
      })
    ;
    $response_manager->method('createProjectsListResponse')->willReturn(new ProjectsListResponse());
    $this->facade->method('getResponseManager')->willReturn($response_manager);
    $this->facade->method('getLoader')->willReturn($this->createStub(ProjectsApiLoader::class));

    $response_code = 0;
    $response_headers = [];
    $this->object->projectsGet('en', 'popular', '', 20, null, 'id', 'pocketcode', $response_code, $response_headers);
    $this->object->projectsGet('en', 'popular', '', 20, null, 'ALL', 'pocketcode', $response_code, $response_headers);
    $this->object->projectsGet('en', 'most_viewed', '', 20, null, 'id', 'pocketcode', $response_code, $response_headers);
    $this->object->projectsGet('en', 'most_viewed', '', 20, null, 'ALL', 'pocketcode', $response_code, $response_headers);

    $this->assertCount(4, array_unique($keys));
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testSharedListCacheSeparatesDebugBuilds(): void
  {
    $this->useViewer(isMinor: false);
    $read_keys = [];
    $write_keys = [];
    $response_manager = $this->createMock(ProjectsResponseManager::class);
    $response_manager->expects($this->exactly(16))->method('getCachedResponse')
      ->willReturnCallback(static function (string $key) use (&$read_keys): null {
        $read_keys[] = $key;

        return null;
      })
    ;
    $response_manager->expects($this->exactly(16))->method('cacheResponse')
      ->willReturnCallback(static function (string $key) use (&$write_keys): void {
        $write_keys[] = $key;
      })
    ;
    $response_manager->method('createProjectsListResponse')->willReturn(new ProjectsListResponse());
    $response_manager->method('createProjectsKeysetResponse')->willReturn(new ProjectsListResponse());
    $this->facade->method('getResponseManager')->willReturn($response_manager);
    $this->facade->method('getLoader')->willReturn($this->createStub(ProjectsApiLoader::class));

    foreach (['popular', 'most_viewed', 'categories', 'brick_projects'] as $category) {
      $first_index = count($read_keys);
      foreach (['BuildType/release', 'BuildType/debug', 'BuildType/release', 'BuildType/debug'] as $user_agent) {
        $request = Request::create('/api/projects', 'GET');
        $request->headers->set('User-Agent', $user_agent);
        $this->request_stack->push($request);

        try {
          $response_code = 0;
          $response_headers = [];
          if ('categories' === $category) {
            $this->object->projectsCategoriesGet('', 'pocketcode', 'en', $response_code, $response_headers);
          } elseif ('brick_projects' === $category) {
            $this->object->docsReferenceBricksTypeProjectsGet('SetXBrick', 20, null, 'id', $response_code, $response_headers);
          } else {
            $this->object->projectsGet('en', $category, '', 20, null, 'id', 'pocketcode', $response_code, $response_headers);
          }

          $this->assertSame(Response::HTTP_OK, $response_code);
        } finally {
          $this->request_stack->pop();
        }
      }

      $this->assertCount($first_index + 4, $read_keys);
      $this->assertNotSame($read_keys[$first_index], $read_keys[$first_index + 1], $category);
      $this->assertSame($read_keys[$first_index], $read_keys[$first_index + 2], $category);
      $this->assertSame($read_keys[$first_index + 1], $read_keys[$first_index + 3], $category);
    }

    $this->assertCount(8, array_unique($read_keys));
    $this->assertSame($read_keys, $write_keys);
  }

  /**
   * The lists hold dates and tags in the request's locale (`hl` cookie first), which can differ from the
   * Accept-Language parameter, so one visitor's language must not be served to another.
   *
   * @throws Exception
   */
  #[Group('unit')]
  public function testSharedListCacheSeparatesRequestLocales(): void
  {
    $this->useViewer(isMinor: false);
    $keys = [];
    $response_manager = $this->createMock(ProjectsResponseManager::class);
    $response_manager->expects($this->exactly(12))->method('getCachedResponse')
      ->willReturnCallback(static function (string $key) use (&$keys): null {
        $keys[] = $key;

        return null;
      })
    ;
    $response_manager->method('createProjectsListResponse')->willReturn(new ProjectsListResponse());
    $response_manager->method('createProjectsKeysetResponse')->willReturn(new ProjectsListResponse());
    $this->facade->method('getResponseManager')->willReturn($response_manager);
    $this->facade->method('getLoader')->willReturn($this->createStub(ProjectsApiLoader::class));

    foreach (['popular', 'most_viewed', 'categories', 'brick_projects'] as $category) {
      $first_index = count($keys);
      foreach (['en', 'de_DE', 'en'] as $request_locale) {
        $request = Request::create('/api/projects', 'GET');
        $request->setLocale($request_locale);
        $this->request_stack->push($request);

        try {
          $response_code = 0;
          $response_headers = [];
          if ('categories' === $category) {
            $this->object->projectsCategoriesGet('', 'pocketcode', 'en', $response_code, $response_headers);
          } elseif ('brick_projects' === $category) {
            $this->object->docsReferenceBricksTypeProjectsGet('SetXBrick', 20, null, 'id', $response_code, $response_headers);
          } else {
            $this->object->projectsGet('en', $category, '', 20, null, 'id', 'pocketcode', $response_code, $response_headers);
          }
        } finally {
          $this->request_stack->pop();
        }
      }

      $this->assertNotSame($keys[$first_index], $keys[$first_index + 1], $category);
      $this->assertSame($keys[$first_index], $keys[$first_index + 2], $category);
    }
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testGuestsUseTheSharedListCache(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);
    $response_manager = $this->createMock(ProjectsResponseManager::class);
    $response_manager->expects($this->exactly(2))->method('getCachedResponse')->willReturn(null);
    $response_manager->expects($this->exactly(2))->method('cacheResponse');
    $response_manager->method('createProjectsListResponse')->willReturn(new ProjectsListResponse());
    $this->facade->method('getResponseManager')->willReturn($response_manager);
    $this->facade->method('getLoader')->willReturn($this->createStub(ProjectsApiLoader::class));

    $response_code = 0;
    $response_headers = [];
    $this->object->projectsGet('en', 'popular', '', 20, null, 'id', 'pocketcode', $response_code, $response_headers);
    $this->object->projectsCategoriesGet('', 'pocketcode', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  /**
   * Unknown flavors and malformed versions are answered, but would let any request add a cache entry.
   *
   * @throws Exception
   */
  #[Group('unit')]
  public function testUnknownFlavorsAndVersionsBypassTheSharedListCache(): void
  {
    $this->useViewer(isMinor: false);
    $response_manager = $this->createMock(ProjectsResponseManager::class);
    $response_manager->expects($this->once())->method('getCachedResponse')->willReturn(null);
    $response_manager->expects($this->once())->method('cacheResponse');
    $response_manager->method('createProjectsListResponse')->willReturn(new ProjectsListResponse());
    $this->facade->method('getResponseManager')->willReturn($response_manager);
    $this->facade->method('getLoader')->willReturn($this->createStub(ProjectsApiLoader::class));

    $response_code = 0;
    $response_headers = [];
    $this->object->projectsGet('en', 'popular', '1.14', 20, null, 'id', 'pocketcode', $response_code, $response_headers);
    $this->object->projectsGet('en', 'popular', '', 20, null, 'id', 'random-'.uniqid(), $response_code, $response_headers);
    $this->object->projectsGet('en', 'most_viewed', 'x'.uniqid(), 20, null, 'id', 'pocketcode', $response_code, $response_headers);
    $this->object->projectsCategoriesGet('1.14; DROP', 'luna', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  private function useViewer(bool $isMinor): void
  {
    $user = $this->createStub(User::class);
    $user->method('isMinor')->willReturn($isMinor);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);
  }

  /** @throws \Exception */
  #[Group('unit')]
  public function testProjectsIdRecommendationsGetNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->object->projectsIdRecommendationsGet('id', 'category', 'en', '', 20, null, '', '', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_NOT_FOUND, $response_code);
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsIdRecommendationsGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(ProjectsApiLoader::class);
    $loader->method('findProjectByID')->willReturn($this->createStub(Project::class));
    $loader->method('getRecommendedProjects')->willReturn([]);
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->object->projectsIdRecommendationsGet('id', 'category', 'en', '', 20, null, '', '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(ProjectsListResponse::class, $response);
  }

  #[Group('unit')]
  public function testProjectsIdRecommendationsGetSimilarRejectsMalformedCursor(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createMock(ProjectsApiLoader::class);
    $loader->method('findProjectByID')->willReturn($this->createStub(Project::class));
    $loader->expects($this->never())->method('getSimilarProjectsKeyset');
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->object->projectsIdRecommendationsGet('id', 'similar', 'en', '', 20, 'not-valid-base64!!!', '', '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertInstanceOf(ProjectsListResponse::class, $response);
    $this->assertSame([], $response->getData());
    $this->assertFalse($response->isHasMore());
  }

  #[Group('unit')]
  public function testProjectsIdRecommendationsGetSimilarDelegatesToSimilarLoaderAndResponseManager(): void
  {
    $response_code = 200;
    $response_headers = [];

    $source = $this->createStub(Project::class);
    $source->method('getPrivate')->willReturn(false);
    $candidate = $this->createStub(Project::class);

    $loader = $this->createMock(ProjectsApiLoader::class);
    $loader->expects($this->once())->method('findProjectByID')->with('src-1', true)->willReturn($source);
    $loader->expects($this->once())
      ->method('getSimilarProjectsKeyset')
      ->with('src-1', '1.0', 6, 'pocketcode', 14, 9, 'prev-1')
      ->willReturn(['projects' => [$candidate], 'scores' => ['cand-1' => 12]])
    ;

    $expected = new ProjectsListResponse(['data' => [], 'has_more' => false, 'next_cursor' => null]);
    $response_manager = $this->createMock(ProjectsResponseManager::class);
    $response_manager->method('sanitizeLocale')->willReturn('en');
    $response_manager->expects($this->once())
      ->method('createSimilarProjectsKeysetResponse')
      ->with([$candidate], ['cand-1' => 12], 5, 'id')
      ->willReturn($expected)
    ;

    $this->facade->method('getLoader')->willReturn($loader);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $cursor = base64_encode('14|9|prev-1');
    $response = $this->object->projectsIdRecommendationsGet('src-1', 'similar', 'en', '1.0', 5, $cursor, 'id', 'pocketcode', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertSame($expected, $response);
  }

  #[Group('unit')]
  public function testProjectsIdRecommendationsGetSimilarBypassesCacheForPrivateProjects(): void
  {
    $response_code = 200;
    $response_headers = [];

    $private_source = $this->createStub(Project::class);
    $private_source->method('getPrivate')->willReturn(true);

    $loader = $this->createMock(ProjectsApiLoader::class);
    $loader->expects($this->once())->method('findProjectByID')->with('priv-1', true)->willReturn($private_source);
    $loader->expects($this->once())
      ->method('getSimilarProjectsKeyset')
      ->willReturn(['projects' => [], 'scores' => []])
    ;

    $expected = new ProjectsListResponse(['data' => [], 'has_more' => false, 'next_cursor' => null]);
    $response_manager = $this->createMock(ProjectsResponseManager::class);
    $response_manager->method('sanitizeLocale')->willReturn('en');
    $response_manager->expects($this->never())->method('getCachedResponse');
    $response_manager->expects($this->never())->method('cacheResponse');
    $response_manager->expects($this->once())
      ->method('createSimilarProjectsKeysetResponse')
      ->with([], [], 10, '')
      ->willReturn($expected)
    ;

    $this->facade->method('getLoader')->willReturn($loader);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->object->projectsIdRecommendationsGet('priv-1', 'similar', 'en', '1.0', 10, null, '', 'pocketcode', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertSame($expected, $response);
  }

  /** @throws \Exception */
  #[Group('unit')]
  public function testProjectsSearchGet(): void
  {
    $loader = $this->createStub(ProjectsApiLoader::class);
    $loader->method('searchProjectsPage')->willReturn(['items' => [], 'has_more' => false]);
    $this->facade->method('getLoader')->willReturn($loader);

    $response_code = 200;
    $response_headers = [];

    $this->object->projectsSearchGet('query', '', 20, null, '', '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  #[Group('unit')]
  #[DataProvider('provideOversizedSearchQueries')]
  public function testProjectsSearchGetRejectsOversizedQueriesBeforeSearching(string $query): void
  {
    $loader = $this->createMock(ProjectsApiLoader::class);
    $loader->expects($this->never())->method('searchProjectsPage');
    $this->facade->method('getLoader')->willReturn($loader);
    $response_code = 200;
    $response_headers = [];

    $response = $this->object->projectsSearchGet($query, '', 20, null, '', '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertInstanceOf(ErrorResponse::class, $response);
    $this->assertSame('invalid_query', $response->getError()?->getType());
  }

  public static function provideOversizedSearchQueries(): \Generator
  {
    yield '201 characters' => [str_repeat('界', 201)];
    yield '21 words' => [str_repeat("cat\t", 20).'jump'];
  }

  #[Group('unit')]
  public function testProjectsSearchGetSearchesForTheNormalizedQuery(): void
  {
    $loader = $this->createMock(ProjectsApiLoader::class);
    $loader->expects($this->once())
      ->method('searchProjectsPage')
      ->with('cat jump', 20, 0, '', '')
      ->willReturn(['items' => [], 'has_more' => false])
    ;
    $this->facade->method('getLoader')->willReturn($loader);
    $response_code = 200;
    $response_headers = [];

    $this->object->projectsSearchGet("  cat \t jump ", '', 20, null, '', '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  /** @throws \Exception */
  #[Group('unit')]
  public function testProjectsCategoriesGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->object->projectsCategoriesGet('', '', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsUserGetUnauthorized(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $response = $this->object->projectsUserGet('', 20, null, '', '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsUserGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('1');
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $response = $this->object->projectsUserGet('', 20, null, '', '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(ProjectsListResponse::class, $response);
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsUserIdGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $request_validator = $this->createStub(ProjectsRequestValidator::class);
    $request_validator->method('validateProfileAccess')->willReturn(true);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $response = $this->object->projectsUserIdGet('id', '', 20, null, '', '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(ProjectsListResponse::class, $response);
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsUserIdGetNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $request_validator = $this->createStub(ProjectsRequestValidator::class);
    $request_validator->method('validateProfileAccess')->willReturn(false);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $response = $this->object->projectsUserIdGet('id', '', 20, null, '', '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsPost(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('isVerified')->willReturn(true);
    $processor = $this->createStub(ProjectsApiProcessor::class);
    $processor->method('addProject')->willReturn($this->createStub(Project::class));
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);
    $this->facade->method('getProcessor')->willReturn($processor);

    $file = $this->createStub(UploadedFile::class);
    $response = $this->object->projectsPost('checksum', $file, 'en', '', false, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CREATED, $response_code);
    $this->assertArrayHasKey('Location', $response_headers);
    $this->assertInstanceOf(ProjectResponse::class, $response);
  }

  #[Group('unit')]
  public function testAResumableUploadRejectedForItsContentReplaysTheVerdict(): void
  {
    [$api, $store, $upload] = $this->resumableUploadWhoseProcessingThrows(new InvalidCatrobatFileException('errors.file.invalid', 527), 1);

    $this->assertSame(422, $this->completeUpload($api, $upload->id));
    $this->assertSame(422, $this->completeUpload($api, $upload->id), 'the retry gets the stored verdict without processing again');
    $rejected = $store->find($upload->id, $this->uploader());
    $this->assertNotNull($rejected);
    $this->assertSame('validation_error', $rejected->failure_type);
    $this->assertSame([], $store->receivedChunks($rejected), 'a verdict frees the chunks');
  }

  #[Group('unit')]
  public function testAResumableUploadHitByAServerFaultKeepsItsChunksForTheNextAttempt(): void
  {
    [$api, $store, $upload] = $this->resumableUploadWhoseProcessingThrows(new \RuntimeException('database gone'), 2);

    $this->assertSame(500, $this->completeUpload($api, $upload->id));
    $kept = $store->find($upload->id, $this->uploader());
    $this->assertNotNull($kept);
    $this->assertFalse($kept->isFinished());
    $this->assertSame([0], $store->receivedChunks($kept));
    $this->assertSame(500, $this->completeUpload($api, $upload->id), 'the retry processes the file again');
  }

  /**
   * Every upload outcome lands in the "upload" log channel at info level, including validation rejections,
   * which the error-triggered main log never kept.
   *
   * @throws Exception
   */
  #[Group('unit')]
  public function testARejectedUploadIsLoggedWithItsReason(): void
  {
    $handler = new TestHandler();
    $api = new ProjectsApi(
      $this->facade,
      $this->reactions_facade,
      $this->createStub(CodeTreeBuilder::class),
      $this->createStub(RemixManager::class),
      $this->createStub(ScreenshotRepository::class),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_upload_daily_log'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_reaction_burst_log'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_download_burst_log'),
      new RequestStack(),
      new \Psr\Log\NullLogger(),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_open_burst_log'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_convert_burst_log'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_convert_daily_log'),
      $this->createStub(ScratchManager::class),
      $this->createStub(ResumableUploadStore::class),
      new Logger('upload', [$handler]),
    );
    $validation_wrapper = $this->createStub(ValidationWrapper::class);
    $validation_wrapper->method('hasError')->willReturn(true);
    $validation_wrapper->method('getErrors')->willReturn(['file' => 'File is too large']);
    $validator = $this->createStub(ProjectsRequestValidator::class);
    $validator->method('validateUploadFile')->willReturn($validation_wrapper);
    $this->facade->method('getRequestValidator')->willReturn($validator);
    $this->facade->method('getAuthenticationManager')->willReturn($this->createStub(AuthenticationManager::class));
    $file = $this->createStub(UploadedFile::class);
    $file->method('getSize')->willReturn(123_456);

    $response_code = 0;
    $response_headers = [];
    $api->projectsPost('checksum', $file, 'en', 'pocketcode', false, null, $response_code, $response_headers);

    $this->assertTrue($handler->hasInfoThatContains('Project upload rejected'));
    $context = $handler->getRecords()[0]->context;
    $this->assertSame('rejected', $context['outcome']);
    $this->assertSame('File is too large', $context['reason']);
    $this->assertSame(123_456, $context['bytes']);
    $this->assertSame('pocketcode', $context['flavor']);
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsPostValidationError(): void
  {
    $response_code = 200;
    $response_headers = [];

    $validator = $this->createStub(ProjectsRequestValidator::class);
    $validation_wrapper = $this->createStub(ValidationWrapper::class);
    $validation_wrapper->method('hasError')->willReturn(true);
    $validator->method('validateUploadFile')->willReturn($validation_wrapper);
    $processor = $this->createStub(ProjectsApiProcessor::class);
    $processor->method('addProject')->willReturn($this->createStub(Project::class));
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $user = $this->createStub(User::class);
    $user->method('isVerified')->willReturn(true);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);
    $this->facade->method('getProcessor')->willReturn($processor);
    $this->facade->method('getRequestValidator')->willReturn($validator);

    $file = $this->createStub(UploadedFile::class);
    $response = $this->object->projectsPost('checksum', $file, 'en', '', false, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertInstanceOf(ErrorResponse::class, $response);
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsPostAddException(): void
  {
    $response_code = 200;
    $response_headers = [];

    $processor = $this->createStub(ProjectsApiProcessor::class);
    $processor->method('addProject')->willThrowException(new \Exception());
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $user = $this->createStub(User::class);
    $user->method('isVerified')->willReturn(true);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);
    $this->facade->method('getProcessor')->willReturn($processor);

    $file = $this->createStub(UploadedFile::class);
    $response = $this->object->projectsPost('checksum', $file, 'en', '', false, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertInstanceOf(ErrorResponse::class, $response);
  }

  /** @throws \Exception */
  #[Group('unit')]
  public function testProjectsIdDelete(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->object->projectsIdDelete('id', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
  }

  /** @throws \Exception */
  #[Group('unit')]
  public function testProjectsExtensionsGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->object->projectsExtensionsGet('en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertSame('Accept-Language', $response_headers['Vary'] ?? null);
  }

  /** @throws \Exception */
  #[Group('unit')]
  public function testProjectsTagsGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->object->projectsTagsGet('', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertSame('Accept-Language', $response_headers['Vary'] ?? null);
  }

  public function testCreateProjectCatrobatFileResponseSanitizesSlashesInName(): void
  {
    $tmp = tempnam(sys_get_temp_dir(), 'catrobat_test_');
    $this->assertIsString($tmp);
    file_put_contents($tmp, 'dummy');
    $file = new File($tmp);

    $response = $this->full_response_manager->createProjectCatrobatFileResponse('abc', $file, 'path/to\project');

    $disposition = $response->headers->get('Content-Disposition');
    $this->assertStringContainsString('path_to_project.catrobat', $disposition);
    $this->assertStringNotContainsString('/', $disposition);

    unlink($tmp);
  }

  public function testProjectsUploadsPostFallsBackToPocketcodeForUnknownFlavor(): void
  {
    $root = sys_get_temp_dir().'/projects-api-flavor-'.bin2hex(random_bytes(4));
    $this->upload_root = $root;
    $store = new ResumableUploadStore($root, 1000);

    $authentication = $this->createStub(AuthenticationManager::class);
    $authentication->method('getAuthenticatedUser')->willReturn($this->uploader());
    $facade = $this->createStub(ProjectsApiFacade::class);
    $facade->method('getAuthenticationManager')->willReturn($authentication);

    $api = new ProjectsApi(
      $facade,
      $this->reactions_facade,
      $this->createStub(CodeTreeBuilder::class),
      $this->createStub(RemixManager::class),
      $this->createStub(ScreenshotRepository::class),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_upload_daily_flavor'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_reaction_burst_flavor'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_download_burst_flavor'),
      new RequestStack(),
      new \Psr\Log\NullLogger(),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_open_burst_flavor'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_convert_burst_flavor'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_convert_daily_flavor'),
      $this->createStub(ScratchManager::class),
      $store,
    );

    $responseCode = 0;
    $responseHeaders = [];
    $invalidRequest = new ProjectUploadSessionRequest(['file_size' => 10, 'flavor' => 'foo']);
    $invalidResponse = $api->projectsUploadsPost($invalidRequest, $responseCode, $responseHeaders);
    $this->assertSame(Response::HTTP_CREATED, $responseCode);
    $this->assertInstanceOf(ProjectUploadSessionResponse::class, $invalidResponse);
    $this->assertSame(Flavor::POCKETCODE, $store->find((string) $invalidResponse->getId(), $this->uploader())?->flavor);

    $validRequest = new ProjectUploadSessionRequest(['file_size' => 10, 'flavor' => Flavor::LUNA]);
    $validResponse = $api->projectsUploadsPost($validRequest, $responseCode, $responseHeaders);
    $this->assertSame(Response::HTTP_CREATED, $responseCode);
    $this->assertInstanceOf(ProjectUploadSessionResponse::class, $validResponse);
    $this->assertSame(Flavor::LUNA, $store->find((string) $validResponse->getId(), $this->uploader())?->flavor);
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsPostCountsOnlyValidFilesAgainstTheDailyLimit(): void
  {
    $invalid = $this->createStub(ValidationWrapper::class);
    $invalid->method('hasError')->willReturn(true);
    $invalid->method('getErrors')->willReturn(['error' => 'Invalid checksum']);
    $validator = $this->createStub(ProjectsRequestValidator::class);
    $validator->method('validateUploadFile')->willReturnCallback(
      fn (string $checksum): ValidationWrapper => 'wrong' === $checksum ? $invalid : $this->createStub(ValidationWrapper::class)
    );
    $processor = $this->createStub(ProjectsApiProcessor::class);
    $processor->method('addProject')->willReturn($this->createStub(Project::class));
    $facade = $this->uploadFacade();
    $facade->method('getRequestValidator')->willReturn($validator);
    $facade->method('getProcessor')->willReturn($processor);
    $api = $this->apiWithOneUploadPerDay($facade, $this->createStub(ResumableUploadStore::class));

    $post = function (string $checksum) use ($api): int {
      $response_code = 0;
      $response_headers = [];
      $api->projectsPost($checksum, $this->createStub(UploadedFile::class), 'en', 'pocketcode', false, null, $response_code, $response_headers);

      return $response_code;
    };

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $post('wrong'));
    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $post('wrong'));
    $this->assertSame(Response::HTTP_CREATED, $post('right'));
    $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $post('right'));
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectsUploadsPostCountsOnlyStartedUploadsAgainstTheDailyLimit(): void
  {
    $this->upload_root = sys_get_temp_dir().'/projects-api-limit-'.bin2hex(random_bytes(4));
    $store = new ResumableUploadStore($this->upload_root, 1000);
    $open = [
      $store->start($this->uploader(), 10, null, 'pocketcode', false, null),
      $store->start($this->uploader(), 10, null, 'pocketcode', false, null),
    ];
    $api = $this->apiWithOneUploadPerDay($this->uploadFacade(), $store);

    $start = static function (int $file_size) use ($api): int {
      $response_code = 0;
      $response_headers = [];
      $api->projectsUploadsPost(new ProjectUploadSessionRequest(['file_size' => $file_size]), $response_code, $response_headers);

      return $response_code;
    };

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $start(1001), 'too large');

    $locks = array_map($store->lock(...), $open);
    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $start(10), 'all open uploads are in use');
    foreach ($locks as $lock) {
      $this->assertNotNull($lock);
      $store->unlock($lock);
    }

    $this->assertSame(Response::HTTP_CREATED, $start(10), 'the refused starts left the one upload of the day');
    $ids = $this->openUploadIds();
    $this->assertCount(2, $ids);

    $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $start(10));
    $this->assertSame($ids, $this->openUploadIds(), 'a start over the limit discards no open upload');
  }

  /**
   * @return list<string>
   */
  private function openUploadIds(): array
  {
    return array_map(basename(...), glob($this->upload_root.'/*') ?: []);
  }

  /**
   * @throws Exception
   */
  private function uploadFacade(): Stub&ProjectsApiFacade
  {
    $authentication = $this->createStub(AuthenticationManager::class);
    $authentication->method('getAuthenticatedUser')->willReturn($this->uploader());
    $facade = $this->createStub(ProjectsApiFacade::class);
    $facade->method('getAuthenticationManager')->willReturn($authentication);

    return $facade;
  }

  /**
   * @throws Exception
   */
  private function apiWithOneUploadPerDay(ProjectsApiFacade $facade, ResumableUploadStore $store): ProjectsApi
  {
    return new ProjectsApi(
      $facade,
      $this->reactions_facade,
      $this->createStub(CodeTreeBuilder::class),
      $this->createStub(RemixManager::class),
      $this->createStub(ScreenshotRepository::class),
      // The policy of upload_daily: the look at the remaining uploads depends on how it answers.
      new RateLimiterFactory(['id' => 'phpunit_projects_upload_daily_one', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '24 hours'], new InMemoryStorage()),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_reaction_burst_one'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_download_burst_one'),
      new RequestStack(),
      new \Psr\Log\NullLogger(),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_open_burst_one'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_convert_burst_one'),
      $this->createNoLimitRateLimiterFactory('phpunit_projects_scratch_convert_daily_one'),
      $this->createStub(ScratchManager::class),
      $store,
    );
  }
}
