<?php

declare(strict_types=1);

namespace App\Moderation;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\User\Notifications\ModerationNotification;
use App\DB\Entity\User\User;
use App\DB\Enum\ContentType;
use App\DB\Enum\ReportCategory;
use App\Project\CatrobatFile\ExtractedFileRepository;
use App\Security\ContentSafety\ContentSafetyScanner;
use App\Storage\Images\ImageVariantLayout;
use App\Storage\ScreenshotRepository;
use App\Studio\StudioManager;
use App\User\UserAvatarService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Sends a project's screenshots and its largest look images (or a studio's cover) to the NSFW scanner and flags
 * the content when images score at or above the threshold and the scanner's second model (NudeNet) confirms them,
 * or did not run (older scanner, error): one such image only queues it for review (it stays
 * visible), two or more looks, or one image at or above the hide threshold, hide it until a moderator has looked.
 * Screenshots never count towards the two: they show the looks. An image the scanner refuses (4xx) or fails on (500) is skipped;
 * scanner down (timeout, 502-504): logged, the scan stops, acts on what it found so far and, if that is
 * nothing, is queued again.
 * Avatars come here only when the scanner was down at the upload, see scanAvatar().
 */
#[AsMessageHandler]
final readonly class ScanContentImagesHandler
{
  /** ModerationNotification::moderation_action telling users that their profile picture was removed. */
  public const string NOTIFICATION_AVATAR_REMOVED = 'avatar_removed';

  /** ponytail: only the largest images of big projects are scanned; raise it if nudity hides in small looks. */
  public const int MAX_IMAGES = 20;

  /** Smaller files are icons or flat shapes. */
  public const int MIN_BYTES = 2_048;

  /** The scanner refuses bodies over 10 MB. */
  public const int MAX_BYTES = 10_000_000;

  /** Doubles with each attempt: 30 min, 1 h, 2 h, 4 h, then every 6 h. */
  public const int RETRY_DELAY_MS = 30 * 60 * 1_000;

  public const int MAX_RETRY_DELAY_MS = 6 * 60 * 60 * 1_000;

  /** About a week of retries; then the job goes to the failed queue, where an admin can start it again. */
  public const int MAX_ATTEMPTS = 31;

  public function __construct(
    private EntityManagerInterface $entity_manager,
    private ExtractedFileRepository $extracted_file_repository,
    private ScreenshotRepository $screenshot_repository,
    private StudioManager $studio_manager,
    private ContentSafetyScanner $scanner,
    private AutoModerationService $auto_moderation,
    private UserAvatarService $user_avatar_service,
    private LoggerInterface $logger,
    // Stricter than the avatar threshold: game art (sprites, horror and fan games) scores high on the model.
    #[Autowire('%env(float:CONTENT_SAFETY_CONTENT_THRESHOLD)%')]
    private float $threshold = 0.97,
    // Drawn and anime art reaches 0.99 too (all false positives in production scored 0.988-0.993), so one image
    // below this only queues the content for review.
    #[Autowire('%env(float:CONTENT_SAFETY_HIDE_THRESHOLD)%')]
    private float $hide_threshold = 0.995,
    #[Autowire('%env(int:CONTENT_SAFETY_HIDE_MIN_IMAGES)%')]
    private int $hide_min_images = 2,
    // NudeNet's "exposed" score an image above the threshold needs: the classifier alone flags drawn game art too.
    #[Autowire('%env(float:CONTENT_SAFETY_CONFIRM_THRESHOLD)%')]
    private float $confirm_threshold = 0.25,
  ) {
  }

  public function __invoke(ScanContentImages $message): void
  {
    $unavailable = false;
    if (ContentType::User->value === $message->content_type) {
      $unavailable = $this->scanAvatar($message->content_id);
    } else {
      $found = $this->scan($message, true, $unavailable);
      // Flagged content is in the moderation queue: a new scan would flag it again after the admin's decision.
      $unavailable = $unavailable && null === $found;
    }

    if (!$unavailable) {
      return;
    }

    $attempt = ($message->attempt ?? 0) + 1;
    if ($attempt > self::MAX_ATTEMPTS) {
      throw new UnrecoverableMessageHandlingException(sprintf('Image scan of %s %s given up: scanner unavailable', $message->content_type, $message->content_id));
    }

    $delay_ms = min(self::RETRY_DELAY_MS << ($attempt - 1), self::MAX_RETRY_DELAY_MS);
    $this->auto_moderation->queueImageScan(ContentType::from($message->content_type), $message->content_id, $delay_ms, $attempt);
  }

  /**
   * The same check as at the upload (UserRequestValidator), on the same stored image: one it would have rejected is
   * removed.
   *
   * @return bool whether the scanner was unavailable
   */
  private function scanAvatar(string $user_id): bool
  {
    $user = $this->entity_manager->find(User::class, $user_id);
    $key = $user?->getAvatarKey();
    if (null === $user || null === $key || '' === $key) {
      return false; // account or avatar deleted meanwhile
    }

    $path = rtrim($this->user_avatar_service->getStorageDir(), '/').'/'
      .ImageVariantLayout::filename($key, ImageVariantLayout::VARIANT_CARD, ImageVariantLayout::DPR_1X, ImageVariantLayout::FORMAT_WEBP);
    $blob = is_file($path) ? @file_get_contents($path) : false;
    if (false === $blob) {
      return false; // the files are gone
    }

    $result = $this->scanner->scanImageBlob($blob);
    if ($result->safe) {
      return $result->unavailable;
    }

    $this->entity_manager->refresh($user);
    if ($user->getAvatarKey() === $key) { // not replaced during the scan
      $user->setAvatar(null);
      $this->user_avatar_service->clearStoredAvatar($user);
      $this->entity_manager->persist(new ModerationNotification($user, ContentType::User->value, $user_id, self::NOTIFICATION_AVATAR_REMOVED));
      $this->entity_manager->flush();
      $this->logger->warning('Avatar of user {id} removed: NSFW score {score}', ['id' => $user_id, 'score' => $result->nsfwScore]);
    }

    return false;
  }

  /**
   * @param bool $unavailable set to true when the scanner went down before all images were scanned
   *
   * @return string|null what was found (null: no image flagged before the end or an outage); flagged when $flag
   */
  public function scan(ScanContentImages $message, bool $flag, bool &$unavailable = false): ?string
  {
    $content_type = ContentType::from($message->content_type);
    $flagged = [];
    $flagged_looks = [];
    foreach ($this->imagePaths($content_type, $message->content_id) as $path => $is_look) {
      $blob = @file_get_contents($path);
      if (false === $blob) {
        continue;
      }

      $result = $this->scanner->scanImageBlob($blob);
      if ($result->invalid) {
        $this->logger->info('Image scan of {type} {id}: scanner refused {image}, skipped', ['type' => $message->content_type, 'id' => $message->content_id, 'image' => basename($path)]);

        continue;
      }

      if ($result->unavailable || $result->skipped) {
        $this->logger->warning('Image scan of {type} {id} stopped: scanner unavailable or disabled', ['type' => $message->content_type, 'id' => $message->content_id]);
        $unavailable = $result->unavailable;

        break;
      }

      if ($result->nsfwScore < $this->threshold) {
        continue;
      }

      if (null !== $result->exposedScore && $result->exposedScore < $this->confirm_threshold) {
        $this->logger->info('Image scan of {type} {id}: {image} has NSFW score {score}, not confirmed (exposed score {exposed}), not flagged', ['type' => $message->content_type, 'id' => $message->content_id, 'image' => basename($path), 'score' => $result->nsfwScore, 'exposed' => $result->exposedScore]);

        continue;
      }

      $flagged[] = ['type' => 'image', 'name' => basename($path), 'score' => $result->nsfwScore];
      if ($is_look) {
        $flagged_looks[md5($blob)] = true; // the same look in two scenes counts once
      }
    }

    if ([] === $flagged) {
      return null;
    }

    usort($flagged, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
    $score = $flagged[0]['score'];
    $hide = count($flagged_looks) >= $this->hide_min_images || $score >= $this->hide_threshold;
    $note = 'Automatic: '.implode('; ', array_map(
      static fn (array $image): string => sprintf('image "%s" has NSFW score %.3f', $image['name'], $image['score']),
      $flagged,
    ));
    if ($flag) {
      $this->auto_moderation->flagForReview(
        $content_type,
        $message->content_id,
        ContentType::Studio === $content_type ? ReportCategory::InappropriateContent : ReportCategory::SexualContent,
        $note,
        $score,
        $flagged,
        $hide,
      );
    }

    return $note.($hide ? ' (hide)' : ' (review only)');
  }

  /**
   * @return array<string, bool> path => whether it is a look (or the studio cover), not a screenshot
   */
  private function imagePaths(ContentType $content_type, string $content_id): array
  {
    if (ContentType::Studio === $content_type) {
      $cover = $this->entity_manager->find(Studio::class, $content_id)?->getCoverAssetPath();
      $path = null === $cover ? null : rtrim($this->studio_manager->getStudioCoverDir(), '/').'/'
        .ImageVariantLayout::filename($cover, ImageVariantLayout::VARIANT_CARD, ImageVariantLayout::DPR_1X, ImageVariantLayout::FORMAT_WEBP);

      return null !== $path && is_file($path) ? [$path => true] : [];
    }

    $project = $this->entity_manager->find(Project::class, $content_id);
    if (null === $project || !$project->getVisible()) {
      return []; // deleted or removed meanwhile: nothing to queue for a moderator
    }

    // The screenshot shown on the site first (it may have been replaced via the API), then the project's own.
    $paths = [$this->screenshot_repository->getScreenshotDir($content_id).$this->screenshot_repository->getScreenshotVariantBasename($content_id).'.png'];
    $dir = $this->extracted_file_repository->loadProjectExtractedFile($project)?->getPath();
    $images = [];
    if (null !== $dir && is_dir($dir)) {
      foreach ((new Finder())->files()->in($dir)->name(['manual_screenshot.png', 'automatic_screenshot.png', 'screenshot.png'])->notPath('~(^|/)images/~') as $file) {
        $paths[] = $file->getPathname();
      }

      foreach ((new Finder())->files()->in($dir)->path('~(^|/)images/~') as $file) {
        $images[$file->getPathname()] = $file->getSize();
      }
    }

    arsort($images);
    $paths = array_fill_keys($paths, false) + array_fill_keys(array_keys($images), true);

    $paths = array_filter($paths, static function (string $path): bool {
      $size = @filesize($path);

      return false !== $size && $size >= self::MIN_BYTES && $size <= self::MAX_BYTES;
    }, ARRAY_FILTER_USE_KEY);

    return array_slice($paths, 0, self::MAX_IMAGES, true);
  }
}
