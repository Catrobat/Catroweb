<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Projects;

use App\Api\Services\Projects\ProjectsApiProcessor;
use App\Api\Services\Projects\ProjectsRequestValidator;
use App\DB\Entity\Project\Project;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\DB\EntityRepository\System\BackgroundJobRepository;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use App\Project\CatrobatFile\ExtractedFileRepository;
use App\Project\CatrobatFile\ProjectFileRepository;
use App\Project\CatrobatFile\ProjectZipReconstructor;
use App\Project\CodeView\CodeViewExportStore;
use App\Project\ProjectManager;
use App\Storage\ScreenshotRepository;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use OpenAPI\Server\Model\UpdateProjectRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(ProjectsApiProcessor::class)]
final class ProjectsApiProcessorTest extends TestCase
{
  /**
   * Redacting an email address makes a text longer: a text at the limit must fail validation once it is sanitized.
   */
  #[Group('unit')]
  #[DataProvider('textAtLimitWithEmailProvider')]
  public function testTextThatOutgrowsTheLimitThroughRedactionFailsValidation(string $field, string $text, string $error): void
  {
    $validator = $this->createValidator();
    $this->assertFalse($validator->validateUpdateRequest(new UpdateProjectRequest([$field => $text]), 'en')->hasError());

    $request = new UpdateProjectRequest([$field => $text]);
    $this->createProcessor()->sanitizeUpdateRequest($request);

    $this->assertStringContainsString('[contact removed]', $request->getName().$request->getDescription().$request->getCredits());
    $this->assertSame($error, $this->createValidator()->validateUpdateRequest($request, 'en')->getError($field));
  }

  public static function textAtLimitWithEmailProvider(): \Generator
  {
    $email = ' x@y.io';
    yield 'ASCII name' => ['name', str_repeat('a', ProjectsRequestValidator::MAX_NAME_LENGTH - 7).$email, 'api.project.nameTooLong'];
    yield 'CJK name' => ['name', str_repeat('游', ProjectsRequestValidator::MAX_NAME_LENGTH - 7).$email, 'api.project.nameTooLong'];
    yield 'description' => ['description', str_repeat('a', ProjectsRequestValidator::MAX_DESCRIPTION_LENGTH - 7).$email, 'api.project.descriptionTooLong'];
    yield 'credits' => ['credits', str_repeat('a', ProjectsRequestValidator::MAX_CREDITS_LENGTH - 7).$email, 'api.project.creditsTooLong'];
  }

  /**
   * Sanitizing costs more than linear time. A text over twice its limit is left alone and rejected as too long.
   */
  #[Group('unit')]
  public function testTextOverTwiceTheLimitIsNotSanitizedAndFailsValidation(): void
  {
    $name = str_repeat('a', 2 * ProjectsRequestValidator::MAX_NAME_LENGTH - 6).' x@y.io';
    $request = new UpdateProjectRequest(['name' => $name]);
    $this->createProcessor()->sanitizeUpdateRequest($request);

    $this->assertSame($name, $request->getName());
    $this->assertSame('api.project.nameTooLong', $this->createValidator()->validateUpdateRequest($request, 'en')->getError('name'));
  }

  #[Group('unit')]
  public function testTextOfTwiceTheLimitIsStillSanitized(): void
  {
    $request = new UpdateProjectRequest(['credits' => str_repeat('a', 2 * ProjectsRequestValidator::MAX_CREDITS_LENGTH - 7).' x@y.io']);
    $this->createProcessor()->sanitizeUpdateRequest($request);

    $this->assertStringContainsString('[contact removed]', (string) $request->getCredits());
  }

  #[Group('unit')]
  public function testSanitizeUpdateRequestKeepsUnsetFieldsUnset(): void
  {
    $request = new UpdateProjectRequest(['name' => 'Clean name']);
    $this->createProcessor()->sanitizeUpdateRequest($request);

    $this->assertSame('Clean name', $request->getName());
    $this->assertNull($request->getDescription());
    $this->assertNull($request->getCredits());
  }

  #[Group('unit')]
  public function testUpdateProjectAcquiresSharedProjectZipLockBeforeLoadingExtractedFile(): void
  {
    $project = new Project();
    $project->setId('proj-1');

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

    $extracted_file = $this->createStub(ExtractedCatrobatFile::class);
    $extracted_repo = $this->createMock(ExtractedFileRepository::class);
    $extracted_repo->expects($this->once())
      ->method('loadProjectExtractedFile')
      ->with($project)
      ->willReturnCallback(static function () use ($events, $extracted_file): ExtractedCatrobatFile {
        $events->append('load');

        return $extracted_file;
      })
    ;
    $extracted_repo->expects($this->once())
      ->method('saveProjectExtractedFile')
      ->willReturnCallback(static function () use ($events): void {
        $events->append('save');
      })
    ;

    $file_repo = $this->createMock(ProjectFileRepository::class);
    $file_repo->expects($this->once())
      ->method('deleteProjectZipFileIfExists')
      ->with('proj-1')
      ->willReturnCallback(static function () use ($events): void {
        $events->append('delete_zip');
      })
    ;

    $processor = new ProjectsApiProcessor(
      $this->createStub(ProjectManager::class),
      $this->createStub(EntityManagerInterface::class),
      $extracted_repo,
      $file_repo,
      $this->createStub(ScreenshotRepository::class),
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(BackgroundJobRepository::class),
      $this->createStub(MessageBusInterface::class),
      $this->createStub(AutoModerationService::class),
      locks: $locks,
    );

    $this->assertTrue($processor->updateProject($project, new UpdateProjectRequest(['name' => 'New name'])));
    $lock_name = ProjectZipReconstructor::lockName('proj-1');
    $this->assertSame(['lock:'.$lock_name, 'load', 'save', 'delete_zip', 'unlock:'.$lock_name], $events->getArrayCopy());
  }

  #[Group('unit')]
  public function testEditingDescriptionQueuesOneCodeViewExport(): void
  {
    $project = new Project();
    $project->setId('proj-1');
    $project->setName('Old name');

    $extracted_file = $this->createStub(ExtractedCatrobatFile::class);
    $extracted_file->method('getName')->willReturn('Old name');
    $extracted_file->method('getDescription')->willReturn('Old description');
    $extracted_file->method('getNotesAndCredits')->willReturn('Old credits');

    $extracted_repo = $this->createMock(ExtractedFileRepository::class);
    $extracted_repo->expects($this->once())->method('loadProjectExtractedFile')->with($project)->willReturn($extracted_file);
    $extracted_repo->expects($this->once())->method('saveProjectExtractedFile')->with($extracted_file);

    $export_store = $this->createMock(CodeViewExportStore::class);
    $export_store->expects($this->once())->method('queue')->with($project);

    $processor = $this->createProcessor($extracted_repo, $export_store);

    $this->assertTrue($processor->updateProject($project, new UpdateProjectRequest(['description' => 'New description'])));
  }

  #[Group('unit')]
  public function testEditingWithoutCodeXmlChangesQueuesNoCodeViewExport(): void
  {
    $project = new Project();
    $project->setId('proj-1');
    $project->setName('Old name');

    $extracted_file = $this->createStub(ExtractedCatrobatFile::class);
    $extracted_file->method('getName')->willReturn('Same name');
    $extracted_file->method('getDescription')->willReturn('Same description');
    $extracted_file->method('getNotesAndCredits')->willReturn('Same credits');

    $extracted_repo = $this->createMock(ExtractedFileRepository::class);
    $extracted_repo->expects($this->once())->method('loadProjectExtractedFile')->with($project)->willReturn($extracted_file);
    $extracted_repo->expects($this->never())->method('saveProjectExtractedFile');

    $export_store = $this->createMock(CodeViewExportStore::class);
    $export_store->expects($this->never())->method('queue');

    $processor = $this->createProcessor($extracted_repo, $export_store);

    $this->assertTrue($processor->updateProject($project, new UpdateProjectRequest([
      'name' => 'Same name',
      'description' => 'Same description',
      'credits' => 'Same credits',
    ])));
  }

  #[Group('unit')]
  public function testFailedScreenshotQueuesNoCodeViewExport(): void
  {
    $project = new Project();
    $project->setId('proj-1');
    $project->setName('Old name');

    $extracted_file = $this->createStub(ExtractedCatrobatFile::class);
    $extracted_file->method('getName')->willReturn('Old name');
    $extracted_file->method('getDescription')->willReturn('Old description');
    $extracted_file->method('getNotesAndCredits')->willReturn('Old credits');

    $extracted_repo = $this->createMock(ExtractedFileRepository::class);
    $extracted_repo->expects($this->exactly(2))->method('loadProjectExtractedFile')->with($project)->willReturn($extracted_file);
    $extracted_repo->expects($this->once())->method('saveProjectExtractedFile')->with($extracted_file);

    $screenshot_repo = $this->createMock(ScreenshotRepository::class);
    $screenshot_repo->expects($this->once())->method('updateProjectAssets')->willThrowException(new \RuntimeException('screenshot error'));

    $export_store = $this->createMock(CodeViewExportStore::class);
    $export_store->expects($this->never())->method('queue');

    $processor = new ProjectsApiProcessor(
      $this->createStub(ProjectManager::class),
      $this->createStub(EntityManagerInterface::class),
      $extracted_repo,
      $this->createStub(ProjectFileRepository::class),
      $screenshot_repo,
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(BackgroundJobRepository::class),
      $this->createStub(MessageBusInterface::class),
      $this->createStub(AutoModerationService::class),
      $export_store,
    );

    $this->assertSame(
      ProjectsApiProcessor::SERVER_ERROR_SCREENSHOT,
      $processor->updateProject($project, new UpdateProjectRequest([
        'description' => 'New description',
        'screenshot' => 'invalid-image',
      ]))
    );
  }

  private function createProcessor(
    ?ExtractedFileRepository $extracted_repo = null,
    ?CodeViewExportStore $export_store = null,
  ): ProjectsApiProcessor {
    return new ProjectsApiProcessor(
      $this->createStub(ProjectManager::class),
      $this->createStub(EntityManagerInterface::class),
      $extracted_repo ?? $this->createStub(ExtractedFileRepository::class),
      $this->createStub(ProjectFileRepository::class),
      $this->createStub(ScreenshotRepository::class),
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(BackgroundJobRepository::class),
      $this->createStub(MessageBusInterface::class),
      $this->createStub(AutoModerationService::class),
      $export_store,
    );
  }

  private function createValidator(): ProjectsRequestValidator
  {
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnArgument(0);

    return new ProjectsRequestValidator(
      $this->createStub(ValidatorInterface::class),
      $translator,
      $this->createStub(UserManager::class),
      $this->createStub(ProjectRepository::class),
    );
  }
}
