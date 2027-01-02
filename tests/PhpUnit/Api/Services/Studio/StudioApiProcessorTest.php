<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Studio;

use App\Api\Services\Studio\StudioApiProcessor;
use App\Api\Services\Studio\StudioRequestValidator;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\Studio\StudioProject;
use App\DB\Entity\User\User;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\Project\ProjectManager;
use App\Studio\StudioManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(StudioApiProcessor::class)]
final class StudioApiProcessorTest extends TestCase
{
  /**
   * Redacting an email address makes a text longer: a text at the limit must fail validation once it is sanitized.
   */
  #[Group('unit')]
  #[DataProvider('textAtLimitWithEmailProvider')]
  public function testTextThatOutgrowsTheLimitThroughRedactionFailsValidation(string $field, string $name, string $description, string $error): void
  {
    $this->assertFalse($this->createValidator()->validateCreate($name, $description, null, 'en')->hasError());

    $processor = $this->createProcessor();
    $sanitized_name = (string) $processor->sanitizeText($name, StudioRequestValidator::MAX_NAME_LENGTH);
    $sanitized_description = (string) $processor->sanitizeText($description, StudioRequestValidator::MAX_DESCRIPTION_LENGTH);

    $this->assertStringContainsString('[contact removed]', $sanitized_name.$sanitized_description);
    $this->assertSame($error, $this->createValidator()->validateCreate($sanitized_name, $sanitized_description, null, 'en')->getError($field));
  }

  public static function textAtLimitWithEmailProvider(): \Generator
  {
    $email = ' x@y.io';
    yield 'name' => ['name', str_repeat('a', 180 - 7).$email, 'Description', 'api.createStudio.nameTooLong'];
    yield 'description' => ['description', 'Valid Studio', str_repeat('a', 3000 - 7).$email, 'api.createStudio.descriptionTooLong'];
  }

  /**
   * trim() keeps zero-width characters, so such a name passes the checks and would be stored empty.
   */
  #[Group('unit')]
  public function testNameOfOnlyInvisibleCharactersIsEmptyOnceSanitized(): void
  {
    $name = "\u{200B}\u{200B}\u{200B}";
    $this->assertFalse($this->createValidator()->validateCreate($name, 'Description', null, 'en')->hasError());

    $sanitized_name = $this->createProcessor()->sanitizeText($name, StudioRequestValidator::MAX_NAME_LENGTH);

    $this->assertSame('', $sanitized_name);
    $this->assertSame(
      'api.createStudio.nameEmpty',
      $this->createValidator()->validateCreate($sanitized_name, 'Description', null, 'en')->getError('name'),
    );
  }

  #[Group('unit')]
  public function testSanitizeTextKeepsAMissingFieldMissing(): void
  {
    $this->assertNull($this->createProcessor()->sanitizeText(null, StudioRequestValidator::MAX_NAME_LENGTH));
  }

  /**
   * Sanitizing is not linear in the text length, so a text that cannot end up within the limit is left alone and
   * rejected by the validation.
   */
  #[Group('unit')]
  public function testTextOverTwiceTheLimitIsNotSanitizedAndFailsValidation(): void
  {
    $name = str_repeat('x@y.io ', 60);

    $this->assertSame($name, $this->createProcessor()->sanitizeText($name, StudioRequestValidator::MAX_NAME_LENGTH));
    $this->assertSame('api.createStudio.nameTooLong', $this->createValidator()->validateCreate($name, 'Description', null, 'en')->getError('name'));
  }

  #[Group('unit')]
  public function testTextJustUnderTwiceTheLimitIsStillSanitized(): void
  {
    $name = str_repeat('a', 2 * StudioRequestValidator::MAX_NAME_LENGTH - 7).' x@y.io';

    $this->assertStringEndsWith('[contact removed]', (string) $this->createProcessor()->sanitizeText($name, StudioRequestValidator::MAX_NAME_LENGTH));
  }

  #[Group('unit')]
  public function testAddProjectTreatsUniqueConstraintViolationAsConflict(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');

    $project = $this->createStub(Project::class);
    $project->method('getUser')->willReturn($user);

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('find')->willReturn($project);

    $studio = $this->createStub(Studio::class);
    $studio_manager = $this->createMock(StudioManager::class);
    $studio_manager->expects($this->once())->method('findStudioProject')->with($studio, $project)->willReturn(null);
    $studio_manager->expects($this->once())
      ->method('addProjectToStudio')
      ->with($user, $studio, $project)
      ->willThrowException($this->createStub(UniqueConstraintViolationException::class))
    ;

    $processor = new StudioApiProcessor(
      $studio_manager,
      $project_manager,
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(AutoModerationService::class),
    );

    $this->assertSame('conflict', $processor->addProject($user, $studio, 'proj-1'));
  }

  #[Group('unit')]
  public function testAddProjectsStopsBatchAfterUniqueConstraintViolationAndMarksRemainingAsFailed(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');

    $project = $this->createStub(Project::class);
    $project->method('getUser')->willReturn($user);

    $project_manager = $this->createMock(ProjectManager::class);
    $project_manager->expects($this->once())->method('find')->with('proj-1')->willReturn($project);

    $studio = $this->createStub(Studio::class);
    $studio_manager = $this->createMock(StudioManager::class);
    $studio_manager->expects($this->once())->method('findStudioProject')->with($studio, $project)->willReturn(null);
    $studio_manager->expects($this->once())
      ->method('addProjectToStudio')
      ->with($user, $studio, $project)
      ->willThrowException($this->createStub(UniqueConstraintViolationException::class))
    ;

    $processor = new StudioApiProcessor(
      $studio_manager,
      $project_manager,
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(AutoModerationService::class),
    );

    $this->assertSame(
      [
        'added' => [],
        'failed' => [
          ['project_id' => 'proj-1', 'reason' => 'conflict'],
          ['project_id' => 'proj-2', 'reason' => 'error'],
        ],
      ],
      $processor->addProjects($user, $studio, ['proj-1', 'proj-2']),
    );
  }

  public function testAddProjectReturnsForbiddenWhenAddProjectToStudioReturnsNull(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');

    $project = $this->createStub(Project::class);
    $project->method('getUser')->willReturn($user);

    $project_manager = $this->createMock(ProjectManager::class);
    $project_manager->expects($this->once())->method('find')->with('proj-1')->willReturn($project);

    $studio = $this->createStub(Studio::class);
    $studio_manager = $this->createMock(StudioManager::class);
    $studio_manager->expects($this->once())->method('findStudioProject')->with($studio, $project)->willReturn(null);
    $studio_manager->expects($this->once())
      ->method('addProjectToStudio')
      ->with($user, $studio, $project)
      ->willReturn(null)
    ;

    $processor = new StudioApiProcessor(
      $studio_manager,
      $project_manager,
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(AutoModerationService::class),
    );

    $this->assertSame('forbidden', $processor->addProject($user, $studio, 'proj-1'));
  }

  #[Group('unit')]
  public function testCheckProjectsSplitsAddableFromRefusedAndRepeatedProjects(): void
  {
    $user = new User();
    $user->setId('user-1');
    $other = new User();
    $other->setId('user-2');

    $projects = [
      'own-private' => new Project()->setUser($user)->setPrivate(true),
      'public' => new Project()->setUser($other),
      'private' => new Project()->setUser($other)->setPrivate(true),
      'in-studio' => new Project()->setUser($other),
    ];
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('find')->willReturnCallback(static fn (string $id): ?Project => $projects[$id] ?? null);
    $studio_manager = $this->createStub(StudioManager::class);
    $studio_manager->method('findStudioProject')->willReturnCallback(
      static fn (Studio $studio, Project $project): ?StudioProject => $project === $projects['in-studio'] ? new StudioProject() : null
    );

    $processor = new StudioApiProcessor(
      $studio_manager,
      $project_manager,
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(AutoModerationService::class),
    );

    $this->assertSame(
      [
        'addable' => ['own-private', 'public'],
        'failed' => [
          ['project_id' => 'public', 'reason' => 'conflict'],
          ['project_id' => 'private', 'reason' => 'not_found'],
          ['project_id' => 'in-studio', 'reason' => 'conflict'],
          ['project_id' => 'missing', 'reason' => 'not_found'],
        ],
      ],
      $processor->checkProjects($user, new Studio(), ['own-private', 'public', 'public', 'private', 'in-studio', 'missing']),
    );
  }

  #[Group('unit')]
  public function testJoinStudioPrivateReturnsConflictWhenJoinRequestIsRejected(): void
  {
    $user = $this->createStub(User::class);
    $studio = $this->createStub(Studio::class);
    $studio->method('isIsPublic')->willReturn(false);

    $studio_manager = $this->createMock(StudioManager::class);
    $studio_manager->expects($this->once())
      ->method('setJoinRequest')
      ->with($user, $studio, StudioJoinRequest::STATUS_PENDING)
      ->willReturn(null)
    ;

    $processor = new StudioApiProcessor(
      $studio_manager,
      $this->createStub(ProjectManager::class),
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(AutoModerationService::class),
    );

    $this->assertSame(StudioApiProcessor::JOIN_CONFLICT, $processor->joinStudio($user, $studio));
  }

  #[Group('unit')]
  public function testJoinStudioPrivateReturnsOkWhenJoinRequestIsCreated(): void
  {
    $user = $this->createStub(User::class);
    $studio = $this->createStub(Studio::class);
    $studio->method('isIsPublic')->willReturn(false);

    $studio_manager = $this->createMock(StudioManager::class);
    $studio_manager->expects($this->once())
      ->method('setJoinRequest')
      ->with($user, $studio, StudioJoinRequest::STATUS_PENDING)
      ->willReturn($this->createStub(StudioJoinRequest::class))
    ;

    $processor = new StudioApiProcessor(
      $studio_manager,
      $this->createStub(ProjectManager::class),
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(AutoModerationService::class),
    );

    $this->assertSame(StudioApiProcessor::JOIN_OK, $processor->joinStudio($user, $studio));
  }

  #[Group('unit')]
  public function testJoinStudioPublicReturnsNoAdminWhenStudioHasNoAdmin(): void
  {
    $user = $this->createStub(User::class);
    $studio = $this->createStub(Studio::class);
    $studio->method('isIsPublic')->willReturn(true);

    $studio_manager = $this->createMock(StudioManager::class);
    $studio_manager->expects($this->once())
      ->method('getStudioAdmin')
      ->with($studio)
      ->willReturn(null)
    ;

    $processor = new StudioApiProcessor(
      $studio_manager,
      $this->createStub(ProjectManager::class),
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(AutoModerationService::class),
    );

    $this->assertSame(StudioApiProcessor::JOIN_NO_ADMIN, $processor->joinStudio($user, $studio));
  }

  private function createProcessor(): StudioApiProcessor
  {
    return new StudioApiProcessor(
      $this->createStub(StudioManager::class),
      $this->createStub(ProjectManager::class),
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(AutoModerationService::class),
    );
  }

  private function createValidator(): StudioRequestValidator
  {
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnArgument(0);

    return new StudioRequestValidator($this->createStub(ValidatorInterface::class), $translator, $this->createStub(StudioManager::class));
  }
}
