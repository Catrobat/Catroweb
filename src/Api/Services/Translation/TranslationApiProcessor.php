<?php

declare(strict_types=1);

namespace App\Api\Services\Translation;

use App\Api\Services\Base\AbstractApiProcessor;
use App\DB\Entity\Project\Project;
use App\DB\Enum\ContentType;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\Translation\TranslationDelegate;

class TranslationApiProcessor extends AbstractApiProcessor
{
  public function __construct(
    private readonly TranslationDelegate $translation_delegate,
    private readonly TextSanitizer $text_sanitizer,
    private readonly AutoModerationService $auto_moderation,
  ) {
  }

  /**
   * Censored like the project's own texts (PATCH /api/projects/{id}). Runs before validation: redaction can make a
   * text longer, so the length limits are checked on what gets stored.
   */
  public function sanitizeText(string $text, int $max_length): string
  {
    if (TextSanitizer::isTooLongToSanitize($text, $max_length)) {
      return $text;
    }

    return (string) $this->text_sanitizer->sanitize($text);
  }

  /**
   * Expects a text from sanitizeText(). An adults-only signal hides the project for review.
   */
  public function saveCustomTranslation(Project $project, string $field, string $language, string $text): bool
  {
    $saved = match ($field) {
      'name' => $this->translation_delegate->addProjectNameCustomTranslation($project, $language, $text),
      'description' => $this->translation_delegate->addProjectDescriptionCustomTranslation($project, $language, $text),
      'credit' => $this->translation_delegate->addProjectCreditCustomTranslation($project, $language, $text),
      default => false,
    };

    if ($saved) {
      $this->auto_moderation->flagAgeSignal(ContentType::Project, (string) $project->getId(), ...['credit' === $field ? 'credits' : $field => $text]);
    }

    return $saved;
  }

  public function deleteCustomTranslation(Project $project, string $field, string $language): bool
  {
    return match ($field) {
      'name' => $this->translation_delegate->deleteProjectNameCustomTranslation($project, $language),
      'description' => $this->translation_delegate->deleteProjectDescriptionCustomTranslation($project, $language),
      'credit' => $this->translation_delegate->deleteProjectCreditCustomTranslation($project, $language),
      default => false,
    };
  }
}
