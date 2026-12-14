<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Projects;

use App\Api\Services\Projects\ProjectsApiProcessor;
use App\Api\Services\Projects\ProjectsRequestValidator;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\DB\EntityRepository\System\BackgroundJobRepository;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\Project\CatrobatFile\ExtractedFileRepository;
use App\Project\CatrobatFile\ProjectFileRepository;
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

  private function createProcessor(): ProjectsApiProcessor
  {
    return new ProjectsApiProcessor(
      $this->createStub(ProjectManager::class),
      $this->createStub(EntityManagerInterface::class),
      $this->createStub(ExtractedFileRepository::class),
      $this->createStub(ProjectFileRepository::class),
      $this->createStub(ScreenshotRepository::class),
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(BackgroundJobRepository::class),
      $this->createStub(MessageBusInterface::class),
      $this->createStub(AutoModerationService::class),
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
