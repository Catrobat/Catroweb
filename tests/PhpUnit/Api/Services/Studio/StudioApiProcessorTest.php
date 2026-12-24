<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Studio;

use App\Api\Services\Studio\StudioApiProcessor;
use App\Api\Services\Studio\StudioRequestValidator;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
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

  /**
   * The entity manager is closed once an insert is rejected: this request can store no more of the batch.
   */
  #[Group('unit')]
  public function testBatchAddStopsWhereAParallelRequestAddedAProject(): void
  {
    $user = new User();
    $user->setId('user');
    $project = new Project();
    $project->setUser($user);
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('find')->willReturn($project);

    $calls = 0;
    $studio_manager = $this->createStub(StudioManager::class);
    $studio_manager->method('findStudioProject')->willReturn(null);
    $studio_manager->method('addProjectToStudio')->willReturnCallback(
      function () use (&$calls): StudioProject {
        if (2 === ++$calls) {
          throw $this->createStub(UniqueConstraintViolationException::class);
        }

        return new StudioProject();
      },
    );

    $result = new StudioApiProcessor($studio_manager, $project_manager, $this->createStub(TextSanitizer::class), $this->createStub(AutoModerationService::class))
      ->addProjects($user, new Studio(), ['p1', 'p2', 'p3'])
    ;

    $this->assertSame(['p1'], $result['added']);
    $this->assertSame([['project_id' => 'p2', 'reason' => 'conflict'], ['project_id' => 'p3', 'reason' => 'conflict']], $result['failed']);
  }

  #[Group('unit')]
  public function testJoinRequestStoredByAParallelRequestIsRequested(): void
  {
    $studio_manager = $this->createStub(StudioManager::class);
    $studio_manager->method('setJoinRequest')->willThrowException($this->createStub(UniqueConstraintViolationException::class));
    $studio = new Studio();
    $studio->setIsPublic(false);

    $processor = new StudioApiProcessor($studio_manager, $this->createStub(ProjectManager::class), $this->createStub(TextSanitizer::class), $this->createStub(AutoModerationService::class));

    $this->assertTrue($processor->joinStudio(new User(), $studio));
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
