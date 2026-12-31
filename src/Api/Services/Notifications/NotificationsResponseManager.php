<?php

declare(strict_types=1);

namespace App\Api\Services\Notifications;

use App\Api\Services\Base\AbstractResponseManager;
use App\Api\Traits\KeysetCursorTrait;
use App\DB\Entity\Moderation\ContentModerationAction;
use App\DB\Entity\User\Notifications\CatroNotification;
use App\DB\Entity\User\Notifications\CommentNotification;
use App\DB\Entity\User\Notifications\DocCommentNotification;
use App\DB\Entity\User\Notifications\FollowNotification;
use App\DB\Entity\User\Notifications\LikeNotification;
use App\DB\Entity\User\Notifications\ModerationNotification;
use App\DB\Entity\User\Notifications\NewProjectNotification;
use App\DB\Entity\User\Notifications\ProjectDeletedNotification;
use App\DB\Entity\User\Notifications\ProjectExpiringNotification;
use App\DB\Entity\User\Notifications\ProjectFilesLostNotification;
use App\DB\Entity\User\Notifications\RemixNotification;
use App\DB\Entity\User\Notifications\StudioCommentNotification;
use App\DB\Entity\User\Notifications\StudioDeletionWarningNotification;
use App\DB\Entity\User\Notifications\StudioJoinRequestNotification;
use App\DB\Entity\User\Notifications\StudioProjectNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\Notification\NotificationRepository;
use App\DB\Enum\ContentType;
use App\DB\Enum\ReportCategory;
use App\Docs\DocsLibrary;
use App\Moderation\AutoModerationService;
use App\Moderation\ContentVisibilityManager;
use App\Moderation\ReportProcessor;
use App\Moderation\ScanContentImagesHandler;
use App\System\Commands\Maintenance\PurgeHiddenContentCommand;
use App\User\UserAvatarService;
use OpenAPI\Server\Model\NotificationListResponse;
use OpenAPI\Server\Model\NotificationResponse;
use OpenAPI\Server\Model\NotificationsCountResponse;
use OpenAPI\Server\Service\SerializerInterface;
use Sonata\AdminBundle\Form\Type\Operator\StringOperatorType;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class NotificationsResponseManager extends AbstractResponseManager
{
  use KeysetCursorTrait;

  private const int LOST_FILES_LISTED_NAMES = 10;

  /** Moderation notifications that only admins get: they link to the moderation queue instead of the content. */
  private const array ADMIN_REVIEW_ACTIONS = [
    ContentModerationAction::ACTION_AUTO_HIDDEN,
    ContentModerationAction::ACTION_BRIGADING_SUSPECTED,
    AutoModerationService::ACTION_REVIEW_REQUESTED,
  ];

  public function __construct(
    private readonly TranslatorInterface $request_translator,
    SerializerInterface $serializer,
    \Psr\Cache\CacheItemPoolInterface $cache,
    private readonly NotificationRepository $notification_repository,
    private readonly ContentVisibilityManager $content_visibility_manager,
    private readonly UserAvatarService $user_avatar_service,
    private readonly UrlGeneratorInterface $url_generator,
    private readonly DocsLibrary $docs_library,
  ) {
    parent::__construct($request_translator, $serializer, $cache);
  }

  /**
   * Without a locale the messages follow the request (the `hl` cookie or Accept-Language, see LocaleEventListener),
   * not the trait's `en` fallback. sanitizeLocale() is skipped on purpose: it turns eu_ES, pa_IN and yo_NG into en.
   */
  #[\Override]
  public function trans(string $id, array $parameter = [], ?string $locale = null): string
  {
    return $this->request_translator->trans($id, $parameter, 'catroweb', $locale);
  }

  /** For the Content-Language header. */
  #[\Override]
  public function getLocale(): string
  {
    return $this->request_translator->getLocale();
  }

  private function docCommentsUrl(string $doc_path): string
  {
    return $this->url_generator->generate('docs', ['theme' => 'app', 'path' => 'index' === $doc_path ? '' : $doc_path]).'#comments';
  }

  /**
   * The studio a moderation notification is about, with its page as long as that one opens.
   *
   * @return array{studio: string, studio_name: string|null, url?: string}
   */
  private function moderatedStudio(string $studio_id): array
  {
    $studio = [
      'studio' => $studio_id,
      'studio_name' => $this->content_visibility_manager->getContentName(ContentType::Studio, $studio_id),
    ];
    if ($this->content_visibility_manager->hasStudioPage($studio_id)) {
      $studio['url'] = $this->url_generator->generate('studio_details', ['theme' => 'app', 'id' => $studio_id]);
    }

    return $studio;
  }

  /** The text fields a moderation reason can name (catro-notifications.moderation-reason.text.*). */
  private const array MODERATION_REASON_FIELDS = ['name', 'description', 'credits', 'about', 'currently_working_on', 'username'];

  /**
   * @param array{name?: string|null, note?: string|null, still_hidden?: bool, ...} $appeal
   */
  private function appealResult(string $result, ContentType $content_type, array $appeal): string
  {
    // The name is missing when the content was deleted while the appeal was pending.
    $message = $this->trans('catro-notifications.appeal-result.'.$result.'.'.$content_type->value, ['%name%' => $appeal['name'] ?? '…']);
    if ('approved' === $result) {
      $visibility = ($appeal['still_hidden'] ?? false) ? 'suspended' : 'visible';

      return $message.' '.$this->trans('catro-notifications.appeal-result.'.$visibility);
    }

    $note = $appeal['note'] ?? '';

    return '' === $note ? $message : $message.' '.$this->trans('catro-notifications.appeal-result.note', ['%note%' => $note]);
  }

  /**
   * Kid-friendly and without detector internals: which images or texts, or else the report category.
   *
   * @param array{category?: string, screenshot?: bool, cover?: bool, images?: list<string>, fields?: list<string>, ...}|null $reason
   */
  private function moderationReason(?array $reason): string
  {
    $parts = [];
    // ponytail: the first 5 names, 40 characters each; the admin queue lists them all.
    $images = $reason['images'] ?? [];
    if ([] !== $images) {
      $names = array_map(static fn (string $name): string => mb_strimwidth($name, 0, 40, '…'), array_slice($images, 0, 5));
      $parts[] = $this->trans('catro-notifications.moderation-reason.image', ['%count%' => count($images), '%names%' => implode(', ', $names).(count($images) > 5 ? ', …' : '')]);
    }

    foreach (['screenshot', 'cover'] as $image) {
      if ($reason[$image] ?? false) {
        $parts[] = $this->trans('catro-notifications.moderation-reason.'.$image);
      }
    }

    foreach (array_intersect($reason['fields'] ?? [], self::MODERATION_REASON_FIELDS) as $field) {
      $parts[] = $this->trans('catro-notifications.moderation-reason.text.'.$field);
    }

    $category = ReportCategory::tryFrom($reason['category'] ?? '');
    if ([] === $parts && null !== $category) {
      $parts[] = $this->trans('catro-notifications.moderation-reason.category.'.$category->value);
    }

    return implode(' ', $parts);
  }

  public function createNotificationsCountResponse(User $user): NotificationsCountResponse
  {
    $counts = $this->notification_repository->getUnseenCounts($user);

    return new NotificationsCountResponse($counts);
  }

  /**
   * @param CatroNotification[] $notifications
   */
  public function createNotificationListResponse(array $notifications, bool $has_more, User $user): NotificationListResponse
  {
    $response_items = [];

    foreach ($notifications as $notification) {
      $item = $this->createNotificationResponse($notification, $user);
      if ($item instanceof NotificationResponse) {
        $response_items[] = $item;
      }
    }

    $next_cursor = null;
    if ($has_more && [] !== $notifications) {
      $last_notification = end($notifications);
      $next_cursor = $this->encodeDateKeysetCursor($last_notification->getCreatedAt(), (string) $last_notification->getId());
    }

    return new NotificationListResponse([
      'data' => $response_items,
      'next_cursor' => $next_cursor,
      'has_more' => $has_more,
    ]);
  }

  private function createNotificationResponse(CatroNotification $notification, User $user): ?NotificationResponse
  {
    if ($notification instanceof LikeNotification) {
      if ($notification->getLikeFrom() === $user) {
        return null;
      }

      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'reaction',
        'seen' => $notification->getSeen(),
        'from' => $notification->getLikeFrom()?->getId(),
        'from_name' => $notification->getLikeFrom()?->getUserIdentifier(),
        'project' => $notification->getProject()?->getId(),
        'project_name' => $notification->getProject()?->getName(),
        'avatar' => $this->user_avatar_service->getVariants($notification->getLikeFrom()),
        'message' => $this->trans('catro-notifications.like.message'),
      ]);
    }

    if ($notification instanceof FollowNotification) {
      if ($notification->getFollower() === $user) {
        return null;
      }

      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'follow',
        'seen' => $notification->getSeen(),
        'from' => $notification->getFollower()->getId(),
        'from_name' => $notification->getFollower()->getUserIdentifier(),
        'avatar' => $this->user_avatar_service->getVariants($notification->getFollower()),
        'message' => $this->trans('catro-notifications.follow.message'),
      ]);
    }

    if ($notification instanceof NewProjectNotification) {
      if ($notification->getProject()?->getUser() === $user) {
        return null;
      }

      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'follow',
        'seen' => $notification->getSeen(),
        'from' => $notification->getProject()?->getUser()?->getId(),
        'from_name' => $notification->getProject()?->getUser()?->getUserIdentifier(),
        'project' => $notification->getProject()?->getId(),
        'project_name' => $notification->getProject()?->getName(),
        'avatar' => $this->user_avatar_service->getVariants($notification->getProject()?->getUser()),
        'message' => $this->trans('catro-notifications.project-upload.message'),
      ]);
    }

    if ($notification instanceof CommentNotification) {
      if ($notification->getComment()?->getUser() === $user) {
        return null;
      }

      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'comment',
        'seen' => $notification->getSeen(),
        'from' => $notification->getComment()?->getUser()?->getId(),
        'from_name' => $notification->getComment()?->getUser()?->getUserIdentifier(),
        'project' => $notification->getComment()?->getProject()?->getId(),
        'project_name' => $notification->getComment()?->getProject()?->getName(),
        'avatar' => $this->user_avatar_service->getVariants($notification->getComment()?->getUser()),
        'message' => $this->trans('catro-notifications.comment.message'),
      ]);
    }

    if ($notification instanceof DocCommentNotification) {
      $comment = $notification->getComment();
      $path = (string) $comment?->getDocPath();

      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'comment',
        'seen' => $notification->getSeen(),
        'from' => $comment?->getUser()?->getId(),
        'from_name' => $comment?->getUser()?->getUserIdentifier(),
        'avatar' => $this->user_avatar_service->getVariants($comment?->getUser()),
        'url' => $this->docCommentsUrl($path),
        'message' => $this->trans('catro-notifications.doc-comment.message', [
          '%user_link%' => '%user_link%',
          '%page_title%' => $this->docs_library->page($path, 'en')?->getTitle() ?? $path,
        ]),
      ]);
    }

    if ($notification instanceof RemixNotification) {
      if ($notification->getRemixFrom() === $user) {
        return null;
      }

      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'remix',
        'seen' => $notification->getSeen(),
        'from' => $notification->getRemixFrom()?->getId(),
        'from_name' => $notification->getRemixFrom()?->getUserIdentifier(),
        'project' => $notification->getRemixProgram()?->getId(),
        'project_name' => $notification->getRemixProgram()?->getName(),
        'avatar' => $this->user_avatar_service->getVariants($notification->getRemixFrom()),
        'remixed_project' => $notification->getProject()?->getId(),
        'remixed_project_name' => $notification->getProject()?->getName(),
        'message' => $this->trans('catro-notifications.remix.message'),
      ]);
    }

    if ($notification instanceof ModerationNotification) {
      $message = $notification->getMessage();
      $action = $notification->getModerationAction();
      $is_warning = in_array($action, [ReportProcessor::NOTIFICATION_ADMIN_WARNING, ReportProcessor::NOTIFICATION_ADMIN_HIDE_WARNING], true);
      if ('' === $message && $is_warning) {
        $message = $this->trans('catro-notifications.moderation-warning.message');
      } elseif ('' === $message && ReportProcessor::NOTIFICATION_ADMIN_HIDDEN === $action) {
        $message = $this->trans('catro-notifications.moderation-hidden.message');
      } elseif ('' === $message && ScanContentImagesHandler::NOTIFICATION_AVATAR_REMOVED === $action) {
        $message = $this->trans('catro-notifications.moderation-avatar-removed.message');
      }

      // Reporters' notices are stored in English: show them in the reader's language instead.
      $report_result = match ($action) {
        ReportProcessor::NOTIFICATION_REPORT_ACCEPTED => 'accepted',
        ReportProcessor::NOTIFICATION_REPORT_REJECTED => 'rejected',
        default => null,
      };
      $reported_type = ContentType::tryFrom((string) $notification->getContentType());
      if (null !== $report_result && $reported_type instanceof ContentType) {
        $message = $this->trans('catro-notifications.report-result.'.$report_result.'.'.$reported_type->value);
      }

      // Appeal results are stored in English too. Older ones lack the data to translate them and stay as they are.
      $appeal_result = match ($action) {
        ContentModerationAction::ACTION_APPEAL_APPROVED => 'approved',
        ContentModerationAction::ACTION_APPEAL_REJECTED => 'rejected',
        default => null,
      };
      $appeal = $notification->getModerationReason();
      if (null !== $appeal_result && null !== $appeal && $reported_type instanceof ContentType) {
        $message = $this->appealResult($appeal_result, $reported_type, $appeal);
      }

      $reason = $this->moderationReason($notification->getModerationReason());
      if ('' !== $reason) {
        $message .= ' '.$reason;
      }

      // Only hide_warn and accept hide; said while the content is still hidden (catro:moderation:purge-hidden deletes it).
      $hidden_type = ContentType::tryFrom((string) $notification->getContentType());
      $hidden_id = $notification->getContentId();
      if (in_array($action, [ReportProcessor::NOTIFICATION_ADMIN_HIDE_WARNING, ReportProcessor::NOTIFICATION_ADMIN_HIDDEN], true)
        && $hidden_type instanceof ContentType && null !== $hidden_id
        && $this->content_visibility_manager->isContentHidden($hidden_type, $hidden_id)) {
        $message .= ' '.$this->trans('catro-notifications.moderation-warning.deletion', ['%days%' => PurgeHiddenContentCommand::DAYS]);
      }

      $response = [
        'id' => $notification->getId(),
        'type' => 'moderation',
        'seen' => $notification->getSeen(),
        'message' => $message,
      ];

      $content_type = $notification->getContentType();
      $content_id = $notification->getContentId();

      // Owners get auto_hidden too; only admins can open the queue.
      if (null !== $content_id && ($user->hasRole('ROLE_ADMIN') || $user->isSuperAdmin()) && in_array($action, self::ADMIN_REVIEW_ACTIONS, true)) {
        $response['review_url'] = $this->url_generator->generate('admin_moderation_reports_list', [
          'filter' => ['content_id' => ['type' => StringOperatorType::TYPE_EQUAL, 'value' => $content_id]],
        ]);
      }

      if ('project' === $content_type && null !== $content_id) {
        $response['project'] = $content_id;
        $response['project_name'] = $this->content_visibility_manager->getContentName(ContentType::Project, $content_id);
      } elseif ('comment' === $content_type && null !== $content_id) {
        $response['project'] = $this->content_visibility_manager->getCommentProjectId($content_id);
        $response['project_name'] = $this->content_visibility_manager->getCommentProjectName($content_id);
        $doc_path = $this->content_visibility_manager->getCommentDocPath($content_id);
        if (null !== $doc_path) {
          $response['url'] = $this->docCommentsUrl($doc_path);
        }

        $studio_id = $this->content_visibility_manager->getCommentStudioId($content_id);
        if (null !== $studio_id) {
          $response = array_merge($response, $this->moderatedStudio($studio_id));
        }
      } elseif ('studio' === $content_type && null !== $content_id) {
        $response = array_merge($response, $this->moderatedStudio($content_id));
      }

      return new NotificationResponse($response);
    }

    if ($notification instanceof StudioJoinRequestNotification) {
      $action = $notification->getAction() ?? 'accepted';
      $translationKey = 'accepted' === $action
        ? 'catro-notifications.studio-join-request.accepted'
        : 'catro-notifications.studio-join-request.declined';

      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'studio',
        'seen' => $notification->getSeen(),
        'from' => $notification->getAdminUser()?->getId(),
        'from_name' => $notification->getAdminUser()?->getUserIdentifier(),
        'avatar' => $this->user_avatar_service->getVariants($notification->getAdminUser()),
        'studio' => $notification->getStudio()?->getId(),
        'studio_name' => $notification->getStudio()?->getName(),
        'message' => $this->trans($translationKey, [
          '%studio_name%' => $notification->getStudio()?->getName() ?? '',
        ]),
      ]);
    }

    if ($notification instanceof StudioCommentNotification) {
      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'studio',
        'seen' => $notification->getSeen(),
        'from' => $notification->getCommentUser()?->getId(),
        'from_name' => $notification->getCommentUser()?->getUserIdentifier(),
        'avatar' => $this->user_avatar_service->getVariants($notification->getCommentUser()),
        'studio' => $notification->getStudio()?->getId(),
        'studio_name' => $notification->getStudio()?->getName(),
        'message' => $this->trans('catro-notifications.studio-comment.message', [
          '%user_link%' => '%user_link%',
          '%studio_name%' => $notification->getStudio()?->getName() ?? '',
        ]),
      ]);
    }

    if ($notification instanceof StudioProjectNotification) {
      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'studio',
        'seen' => $notification->getSeen(),
        'from' => $notification->getProjectUser()?->getId(),
        'from_name' => $notification->getProjectUser()?->getUserIdentifier(),
        'project' => $notification->getProject()?->getId(),
        'project_name' => $notification->getProject()?->getName(),
        'avatar' => $this->user_avatar_service->getVariants($notification->getProjectUser()),
        'studio' => $notification->getStudio()?->getId(),
        'studio_name' => $notification->getStudio()?->getName(),
        'message' => $this->trans('catro-notifications.studio-project.message', [
          '%user_link%' => '%user_link%',
          '%program_link%' => '%program_link%',
          '%studio_name%' => $notification->getStudio()?->getName() ?? '',
        ]),
      ]);
    }

    if ($notification instanceof ProjectExpiringNotification) {
      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'project',
        'seen' => $notification->getSeen(),
        'project' => $notification->getProject()?->getId(),
        'project_name' => $notification->getProject()?->getName(),
        'message' => $this->trans('catro-notifications.project-expiring.message', [
          '%program_link%' => '%program_link%',
          '%days%' => (string) ($notification->getExpiryDays() ?? 0),
        ]),
      ]);
    }

    if ($notification instanceof ProjectDeletedNotification) {
      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'project',
        'seen' => $notification->getSeen(),
        'project_name' => $notification->getProjectName(),
        'message' => $this->trans('catro-notifications.project-deleted.message', [
          '%project_name%' => $notification->getProjectName() ?? '',
        ]),
      ]);
    }

    if ($notification instanceof StudioDeletionWarningNotification) {
      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'studio',
        'seen' => $notification->getSeen(),
        'studio' => $notification->getStudio()?->getId(),
        'studio_name' => $notification->getStudioName(),
        'message' => $this->trans('catro-notifications.studio-deletion-warning.'.($notification->isForRequester() ? 'requester' : 'message'), [
          '%studio_name%' => $notification->getStudioName(),
          '%days%' => (string) StudioDeletionWarningNotification::DAYS_UNTIL_DELETION,
        ]),
      ]);
    }

    if ($notification instanceof ProjectFilesLostNotification) {
      $names = array_values($notification->getProjects());
      $listed = implode(', ', array_map(static fn (string $name): string => '"'.$name.'"', array_slice($names, 0, self::LOST_FILES_LISTED_NAMES)));
      $more = count($names) - self::LOST_FILES_LISTED_NAMES;
      if ($more > 0) {
        $listed .= ' '.$this->trans('catro-notifications.project-files-lost.more', ['%count%' => (string) $more]);
      }

      return new NotificationResponse([
        'id' => $notification->getId(),
        'type' => 'project',
        'seen' => $notification->getSeen(),
        'message' => $this->trans('catro-notifications.project-files-lost.message', [
          '%count%' => (string) count($names),
          '%projects%' => $listed,
        ]),
      ]);
    }

    return new NotificationResponse([
      'id' => $notification->getId(),
      'type' => 'other',
      'seen' => $notification->getSeen(),
      'message' => $notification->getMessage(),
    ]);
  }
}
