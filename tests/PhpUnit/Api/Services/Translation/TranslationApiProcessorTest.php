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
  public function testCustomTranslationIsSanitizedAndCheckedForAgeSignals(): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('project-id');

    $sanitizer = $this->createStub(TextSanitizer::class);
    $sanitizer->method('sanitize')->willReturn('censored');

    $delegate = $this->createMock(TranslationDelegate::class);
    $delegate->expects($this->once())->method('addProjectCreditCustomTranslation')->with($project, 'fr', 'censored')->willReturn(true);

    $auto_moderation = $this->createMock(AutoModerationService::class);
    $auto_moderation->expects($this->once())->method('flagAgeSignal')->with(ContentType::Project, 'project-id');

    $processor = new TranslationApiProcessor($delegate, $sanitizer, $auto_moderation);

    $this->assertTrue($processor->saveCustomTranslation($project, 'credit', 'fr', 'raw text'));
  }
}
