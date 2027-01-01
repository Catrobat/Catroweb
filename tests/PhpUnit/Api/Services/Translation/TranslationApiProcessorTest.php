<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Translation;

use App\Api\Services\Translation\TranslationApiProcessor;
use App\DB\Entity\Project\Project;
use App\DB\Enum\ContentType;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\Translation\TranslationDelegate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(TranslationApiProcessor::class)]
final class TranslationApiProcessorTest extends TestCase
{
  #[Group('unit')]
  public function testSanitizeTextCensorsTheText(): void
  {
    $sanitizer = $this->createStub(TextSanitizer::class);
    $sanitizer->method('sanitize')->willReturn('censored');

    $processor = new TranslationApiProcessor($this->createStub(TranslationDelegate::class), $sanitizer, $this->createStub(AutoModerationService::class));

    $this->assertSame('censored', $processor->sanitizeText('raw text', 100));
  }

  #[Group('unit')]
  public function testATextOverTwiceTheLimitIsNotSanitized(): void
  {
    $sanitizer = $this->createMock(TextSanitizer::class);
    $sanitizer->expects($this->never())->method('sanitize');

    $processor = new TranslationApiProcessor($this->createStub(TranslationDelegate::class), $sanitizer, $this->createStub(AutoModerationService::class));
    $text = str_repeat('a', 201);

    $this->assertSame($text, $processor->sanitizeText($text, 100));
  }

  #[Group('unit')]
  public function testATextOfTwiceTheLimitIsStillSanitized(): void
  {
    $sanitizer = $this->createStub(TextSanitizer::class);
    $sanitizer->method('sanitize')->willReturn('censored');

    $processor = new TranslationApiProcessor($this->createStub(TranslationDelegate::class), $sanitizer, $this->createStub(AutoModerationService::class));

    $this->assertSame('censored', $processor->sanitizeText(str_repeat('a', 200), 100));
  }

  #[Group('unit')]
  public function testCustomTranslationIsSavedAndCheckedForAgeSignals(): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('project-id');

    $delegate = $this->createMock(TranslationDelegate::class);
    $delegate->expects($this->once())->method('addProjectCreditCustomTranslation')->with($project, 'fr', 'censored')->willReturn(true);

    $auto_moderation = $this->createMock(AutoModerationService::class);
    $auto_moderation->expects($this->once())->method('flagAgeSignal')->with(ContentType::Project, 'project-id');

    $processor = new TranslationApiProcessor($delegate, $this->createStub(TextSanitizer::class), $auto_moderation);

    $this->assertTrue($processor->saveCustomTranslation($project, 'credit', 'fr', 'censored'));
  }
}
