<?php

declare(strict_types=1);

namespace App\Translation;

use App\DB\Entity\Project\Project;
use App\DB\EntityRepository\Translation\ProjectCustomTranslationRepository;
use App\DB\EntityRepository\Translation\ProjectMachineTranslationRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Languages;
use Symfony\Component\Messenger\MessageBusInterface;

class TranslationDelegate
{
  private const string JOB_QUEUED = 'queued';
  private const string JOB_FAILED = 'failed';
  private const string JOB_UNSUPPORTED = 'unsupported';
  // Per LibreTranslate call: a 1,300-character description took 42 s on the production container.
  private const int JOB_CALL_TIMEOUT = 120;
  // A queued job older than this is presumed lost and queued again: long descriptions/credits split into multiple calls.
  private const int JOB_QUEUED_TTL = 10 * self::JOB_CALL_TIMEOUT + 60;
  // A failure is reported to the next request within this time.
  private const int JOB_FAILED_TTL = 180;
  // Finished pieces of a project translation stay cached so a retry only translates missing pieces.
  private const int PIECE_CACHE_TTL = 86_400;
  // Comment translations are cached for 30 days.
  private const int COMMENT_CACHE_TTL = 2_592_000;

  public function __construct(
    private readonly ProjectCustomTranslationRepository $project_custom_translation_repository,
    private readonly ProjectMachineTranslationRepository $project_machine_translation_repository,
    private readonly LibreTranslateApi $api,
    private readonly CacheItemPoolInterface $cache,
    private readonly MessageBusInterface $message_bus,
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * @throws \InvalidArgumentException
   */
  public function addProjectNameCustomTranslation(Project $project, string $target_language, string $name_translation): bool
  {
    $this->validateLanguage($target_language);

    return $this->project_custom_translation_repository->addNameTranslation($project, $target_language, $name_translation);
  }

  /**
   * @throws \InvalidArgumentException
   */
  public function getProjectNameCustomTranslation(Project $project, string $target_language): ?string
  {
    $this->validateLanguage($target_language);

    return $this->project_custom_translation_repository->getNameTranslation($project, $target_language);
  }

  /**
   * @throws \InvalidArgumentException
   */
  public function deleteProjectNameCustomTranslation(Project $project, string $target_language): bool
  {
    $this->validateLanguage($target_language);

    return $this->project_custom_translation_repository->deleteNameTranslation($project, $target_language);
  }

  /**
   * @throws \InvalidArgumentException
   */
  public function addProjectDescriptionCustomTranslation(Project $project, string $target_language, string $description_translation): bool
  {
    $this->validateLanguage($target_language);

    return $this->project_custom_translation_repository->addDescriptionTranslation($project, $target_language, $description_translation);
  }

  /**
   * @throws \InvalidArgumentException
   */
  public function getProjectDescriptionCustomTranslation(Project $project, string $target_language): ?string
  {
    $this->validateLanguage($target_language);

    return $this->project_custom_translation_repository->getDescriptionTranslation($project, $target_language);
  }

  /**
   * @throws \InvalidArgumentException
   */
  public function deleteProjectDescriptionCustomTranslation(Project $project, string $target_language): bool
  {
    $this->validateLanguage($target_language);

    return $this->project_custom_translation_repository->deleteDescriptionTranslation($project, $target_language);
  }

  /**
   * @throws \InvalidArgumentException
   */
  public function addProjectCreditCustomTranslation(Project $project, string $target_language, string $credit_translation): bool
  {
    $this->validateLanguage($target_language);

    return $this->project_custom_translation_repository->addCreditTranslation($project, $target_language, $credit_translation);
  }

  /**
   * @throws \InvalidArgumentException
   */
  public function getProjectCreditCustomTranslation(Project $project, string $target_language): ?string
  {
    $this->validateLanguage($target_language);

    return $this->project_custom_translation_repository->getCreditTranslation($project, $target_language);
  }

  /**
   * @throws \InvalidArgumentException
   */
  public function deleteProjectCreditCustomTranslation(Project $project, string $target_language): bool
  {
    $this->validateLanguage($target_language);

    return $this->project_custom_translation_repository->deleteCreditTranslation($project, $target_language);
  }

  /**
   * The cached translation of the project's current texts, or null when there is none yet.
   *
   * @return array<TranslationResult|null>|null
   *
   * @throws \InvalidArgumentException
   */
  public function getCachedProjectTranslation(Project $project, ?string $source_language, string $target_language): ?array
  {
    [$source_language, $target_language] = $this->machineLanguages($source_language, $target_language);

    return $this->project_machine_translation_repository->getCachedTranslation($project, $source_language, $target_language);
  }

  /**
   * Queues the translation unless it is queued already. $may_queue is asked only before a new job is queued.
   *
   * @param \Closure(): bool $may_queue
   *
   * @throws \InvalidArgumentException
   */
  public function requestProjectTranslation(Project $project, ?string $source_language, string $target_language, \Closure $may_queue): ProjectTranslationJob
  {
    [$source_language, $target_language] = $this->machineLanguages($source_language, $target_language);
    $key = $this->jobKey($project, $source_language, $target_language);
    $state = $this->jobState($key);
    if (null !== $state) {
      return $state;
    }

    if (!$may_queue()) {
      return ProjectTranslationJob::Refused;
    }

    $this->cache->save($this->cache->getItem($key)->set(self::JOB_QUEUED)->expiresAfter(self::JOB_QUEUED_TTL));
    $this->message_bus->dispatch(new TranslateProject((string) $project->getId(), $source_language, $target_language));

    // Tests run the job right here (sync transport).
    return $this->jobState($key) ?? ProjectTranslationJob::Queued;
  }

  /**
   * The queued job's state, or null when there is none. A failure is reported once, then forgotten.
   */
  private function jobState(string $key): ?ProjectTranslationJob
  {
    $state = match ($this->cache->getItem($key)->get()) {
      self::JOB_QUEUED => ProjectTranslationJob::Queued,
      self::JOB_FAILED => ProjectTranslationJob::Failed,
      self::JOB_UNSUPPORTED => ProjectTranslationJob::Unsupported,
      default => null,
    };
    if (ProjectTranslationJob::Failed === $state || ProjectTranslationJob::Unsupported === $state) {
      $this->cache->deleteItem($key);
    }

    return $state;
  }

  /**
   * Translates and caches the project's texts (TranslateProject job). Takes about 1 s per 30 characters. Never throws:
   * the waiting page learns about a failure from the job state.
   */
  public function translateProject(Project $project, ?string $source_language, string $target_language): void
  {
    $key = $this->jobKey($project, $source_language, $target_language);
    $state = self::JOB_FAILED;
    try {
      if ($this->translateAndCache($project, $source_language, $target_language)) {
        $this->cache->deleteItem($key);

        return;
      }
    } catch (UnsupportedLanguageException) {
      // LibreTranslateApi logged it; not an outage.
      $state = self::JOB_UNSUPPORTED;
    } catch (\Throwable $e) {
      // The infra watchdog counts the "Machine translation failed" prefix.
      $this->logger->error('Machine translation failed: project job: '.$e->getMessage(), ['exception' => $e, 'project' => $project->getId()]);
    }

    $this->cache->save($this->cache->getItem($key)->set($state)->expiresAfter(self::JOB_FAILED_TTL));
  }

  private function translateAndCache(Project $project, ?string $source_language, string $target_language): bool
  {
    // Already done by an earlier job for the same languages.
    if (null !== $this->project_machine_translation_repository->getCachedTranslation($project, $source_language, $target_language)) {
      return true;
    }

    $texts = ['name' => $project->getName(), 'description' => $project->getDescription(), 'credits' => $project->getCredits()];
    $source = $source_language;
    if (null === $source) {
      $available = array_filter($texts, static fn (?string $text): bool => null !== $text && '' !== trim($text));
      if ([] === $available) {
        return false;
      }

      $detected = $this->api->detectLanguage(implode("\n", $available));
      $source = null !== $detected && '' !== $detected['language'] ? $detected['language'] : null;
      if (null === $source) {
        return false;
      }
    }

    $translated = [];
    foreach ($texts as $field => $text) {
      // Uploads store missing descriptions and credits as ''; there is nothing to translate or show.
      if (null === $text || '' === trim($text)) {
        continue;
      }

      $field_translation = $this->translateField($text, $source, $target_language);
      if (null === $field_translation) {
        return false;
      }

      $translated[$field] = $field_translation;
    }

    $name = $translated['name'] ?? null;
    if (null === $name) {
      return false;
    }

    $this->project_machine_translation_repository->cacheTranslation($project, $source, $target_language, null === $source_language, $name, $translated['description'] ?? null, $translated['credits'] ?? null);

    return true;
  }

  private function translateField(string $text, string $source, string $target_language): ?string
  {
    $assembled = '';
    foreach (TextSplitter::split($text) as [$piece, $separator]) {
      if ('' === trim($piece)) {
        $assembled .= $piece.$separator;
        continue;
      }

      $piece_key = 'project_translation_piece.'.hash('sha256', $source."\0".$target_language."\0".$piece);
      $item = $this->cache->getItem($piece_key);
      $cached = $item->get();
      if ($item->isHit() && is_string($cached)) {
        $assembled .= $cached.$separator;
        continue;
      }

      // LibreTranslateApi logs the failure.
      $result = $this->api->translate($piece, $source, $target_language, self::JOB_CALL_TIMEOUT);
      if (!$result instanceof TranslationResult) {
        return null;
      }

      $this->cache->save($item->set($result->translation)->expiresAfter(self::PIECE_CACHE_TTL));
      $assembled .= $result->translation.$separator;
    }

    return $assembled;
  }

  /**
   * @phpstan-impure
   *
   * @throws \InvalidArgumentException
   * @throws UnsupportedLanguageException
   */
  public function translate(string $text, ?string $source_language, string $target_language): ?TranslationResult
  {
    [$source_language, $target_language] = $this->machineLanguages($source_language, $target_language);

    $key = 'comment_translation.'.hash('sha256', ($source_language ?? 'auto')."\0".$target_language."\0".$text);
    $item = $this->cache->getItem($key);
    $cached = $item->get();
    if ($item->isHit() && is_array($cached) && is_string($cached['translation'] ?? null)) {
      $result = new TranslationResult();
      $result->translation = $cached['translation'];
      $result->detected_source_language = is_string($cached['detected_source_language'] ?? null) ? $cached['detected_source_language'] : null;
      $result->cache = LibreTranslateApi::PROVIDER;

      return $result;
    }

    $result = $this->api->translate($text, $source_language, $target_language);
    if (!$result instanceof TranslationResult) {
      return null;
    }

    if (isset($result->translation) && '' !== trim($result->translation)) {
      $this->cache->save($item->set([
        'translation' => $result->translation,
        'detected_source_language' => $result->detected_source_language,
      ])->expiresAfter(self::COMMENT_CACHE_TTL));
    }

    return $result;
  }

  /**
   * @return array{0: string|null, 1: string}
   *
   * @throws \InvalidArgumentException
   */
  public function machineLanguages(?string $source_language, string $target_language): array
  {
    $source_language = $this->machineLanguage($source_language);
    $target_language = $this->machineLanguage($target_language);
    $this->validateLanguage($source_language);
    $this->validateLanguage($target_language);

    return [$source_language, $target_language];
  }

  private function jobKey(Project $project, ?string $source_language, string $target_language): string
  {
    return 'project_translation.'.$project->getId().'.'.($source_language ?? 'auto').'.'.$target_language;
  }

  /**
   * Site locales like sr_SP or ha_HG carry no real country; machine translation only needs the language.
   *
   * @return ($language is null ? null : string)
   */
  private function machineLanguage(?string $language): ?string
  {
    if (null !== $language && 1 === preg_match('/^([a-z]{2})-([A-Z]{2})$/', $language, $m) && !Countries::exists($m[2])) {
      return $m[1];
    }

    return $language;
  }

  private function validateLanguage(?string $language): void
  {
    if (2 === strlen((string) $language)) {
      if (strtolower((string) $language) != $language) {
        throw new \InvalidArgumentException('2-character language code has to be lower case');
      }

      if (!Languages::exists($language)) {
        throw new \InvalidArgumentException('2-character language code is invalid');
      }
    } elseif (5 === strlen((string) $language)) {
      if ('-' !== $language[2]) {
        throw new \InvalidArgumentException('Invalid 5-character language code format');
      }

      $language_code = substr((string) $language, 0, 2);
      $country_code = substr((string) $language, 3, 2);

      if (strtolower($language_code) !== $language_code) {
        throw new \InvalidArgumentException('5-character language code has to contain lower case language code');
      }

      if (!Languages::exists($language_code)) {
        throw new \InvalidArgumentException('language code in 5-character language code is invalid');
      }

      if (strtoupper($country_code) !== $country_code) {
        throw new \InvalidArgumentException('5-character language code has to contain upper case country code');
      }

      if (!Countries::exists($country_code)) {
        throw new \InvalidArgumentException('country code in 5-character language code is invalid');
      }
    } elseif (null !== $language) {
      throw new \InvalidArgumentException('language has to be null, 2-character or 5-character language code');
    }
  }
}
