<?php

declare(strict_types=1);

namespace App\User;

use App\DB\Entity\Moderation\ContentReport;
use App\DB\Entity\Project\ProjectLike;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\Notifications\CatroNotification;
use App\DB\Entity\User\User;
use App\DB\Enum\ReportState;
use Doctrine\ORM\EntityManagerInterface;
use OpenAPI\Server\Model\UserDataExportResponse;
use OpenAPI\Server\Model\UserDataExportResponseCommentsInner;
use OpenAPI\Server\Model\UserDataExportResponseFollowersInner;
use OpenAPI\Server\Model\UserDataExportResponseNotificationsInner;
use OpenAPI\Server\Model\UserDataExportResponseProfile;
use OpenAPI\Server\Model\UserDataExportResponseProjectsInner;
use OpenAPI\Server\Model\UserDataExportResponseReactionsInner;
use OpenAPI\Server\Model\UserDataExportResponseReportsInner;
use OpenAPI\Server\Model\UserDataExportResponseStudiosInner;

/**
 * The personal data stored about an account, for the account's owner (GET /api/users/me/data-export) and for the parent
 * of a child (parent portal).
 */
class UserDataExporter
{
  public function __construct(private readonly EntityManagerInterface $entity_manager)
  {
  }

  public function export(User $user): UserDataExportResponse
  {
    $profile = new UserDataExportResponseProfile([
      'id' => $user->getId(),
      'username' => $user->getUsername(),
      'email' => $user->getEmail(),
      'about' => $user->getAbout(),
      'currently_working_on' => $user->getCurrentlyWorkingOn(),
      'created_at' => $this->toDateTime($user->getCreatedAt()),
      'date_of_birth' => $user->getDateOfBirth()?->format('Y-m-d'),
      'parent_email' => $user->getParentEmail(),
      'consent_status' => $user->getConsentStatus(),
    ]);

    $projects = [];
    foreach ($user->getProjects() as $project) {
      $projects[] = new UserDataExportResponseProjectsInner([
        'id' => $project->getId(),
        'name' => $project->getName(),
        'description' => $project->getDescription(),
        'uploaded_at' => $project->getUploadedAt(),
        'views' => $project->getViews(),
        'downloads' => $project->getDownloads(),
        'private' => $project->getPrivate(),
      ]);
    }

    /** @var UserComment[] $userComments */
    $userComments = $this->entity_manager->createQueryBuilder()
      ->select('c')
      ->from(UserComment::class, 'c')
      ->where('c.user = :userId')
      ->setParameter('userId', $user->getId())
      ->getQuery()
      ->getResult()
    ;

    $comments = [];
    foreach ($userComments as $comment) {
      $comments[] = new UserDataExportResponseCommentsInner([
        'id' => $comment->getId(),
        'text' => $comment->getText(),
        'posted_at' => $comment->getUploadDate(),
        'parent_id' => $comment->getParentId(),
        'project_id' => $comment->getProject()?->getId(),
        'studio_id' => $comment->getStudio()?->getId(),
      ]);
    }

    $reactions = [];
    foreach ($user->getLikes() as $like) {
      $reactions[] = new UserDataExportResponseReactionsInner([
        'project_id' => $like->getProgramId(),
        'type' => ProjectLike::$TYPE_NAMES[$like->getType()] ?? 'unknown',
        'created_at' => $like->getCreatedAt(),
      ]);
    }

    $followers = $this->loadRelatedUsers($user, 'f.following');
    $following = $this->loadRelatedUsers($user, 'f.followers');

    return new UserDataExportResponse([
      'exported_at' => new \DateTime(),
      'profile' => $profile,
      'projects' => $projects,
      'comments' => $comments,
      'reactions' => $reactions,
      'followers' => $followers,
      'following' => $following,
      'reports' => $this->loadReports($user),
      'notifications' => $this->loadNotifications($user),
      'studios' => $this->loadStudios($user),
    ]);
  }

  /**
   * @return UserDataExportResponseReportsInner[]
   */
  private function loadReports(User $user): array
  {
    /** @var ContentReport[] $reports */
    $reports = $this->entity_manager->getRepository(ContentReport::class)->findBy(['reporter' => $user], ['created_at' => 'ASC']);

    return array_map(
      fn (ContentReport $report): UserDataExportResponseReportsInner => new UserDataExportResponseReportsInner([
        'id' => $report->getId(),
        'content_type' => $report->getContentType(),
        'content_id' => $report->getContentId(),
        'category' => $report->getCategory(),
        'note' => $report->getNote(),
        'state' => strtolower(ReportState::from($report->getState())->name),
        'created_at' => $report->getCreatedAt(),
        'resolved_at' => $report->getResolvedAt(),
      ]),
      $reports,
    );
  }

  /**
   * @return UserDataExportResponseNotificationsInner[]
   */
  private function loadNotifications(User $user): array
  {
    /** @var CatroNotification[] $notifications */
    $notifications = $this->entity_manager->getRepository(CatroNotification::class)->findBy(['user' => $user], ['created_at' => 'ASC']);

    return array_map(
      fn (CatroNotification $notification): UserDataExportResponseNotificationsInner => new UserDataExportResponseNotificationsInner([
        'id' => $notification->getId(),
        'type' => $notification->getType(),
        'title' => $notification->getTitle(),
        'message' => $notification->getMessage(),
        'seen' => $notification->getSeen(),
        'created_at' => $this->toDateTime($notification->getCreatedAt()),
      ]),
      $notifications,
    );
  }

  /**
   * @return UserDataExportResponseStudiosInner[]
   */
  private function loadStudios(User $user): array
  {
    /** @var StudioUser[] $memberships */
    $memberships = $this->entity_manager->getRepository(StudioUser::class)->findBy(['user' => $user], ['created_on' => 'ASC']);

    return array_map(
      static fn (StudioUser $membership): UserDataExportResponseStudiosInner => new UserDataExportResponseStudiosInner([
        'studio_id' => $membership->getStudio()->getId(),
        'studio_name' => $membership->getStudio()->getName(),
        'role' => $membership->getRole(),
        'status' => $membership->getStatus(),
        'joined_at' => $membership->getCreatedOn(),
      ]),
      $memberships,
    );
  }

  /**
   * @return UserDataExportResponseFollowersInner[]
   */
  private function loadRelatedUsers(User $user, string $joinRelation): array
  {
    /** @var User[] $users */
    $users = $this->entity_manager->createQueryBuilder()
      ->select('f')
      ->from(User::class, 'f')
      ->join($joinRelation, 'u')
      ->where('u.id = :userId')
      ->setParameter('userId', $user->getId())
      ->getQuery()
      ->getResult()
    ;

    return array_map(
      static fn (User $f): UserDataExportResponseFollowersInner => new UserDataExportResponseFollowersInner([
        'id' => $f->getId(),
        'username' => $f->getUsername(),
      ]),
      $users,
    );
  }

  private function toDateTime(?\DateTimeInterface $dateTime): ?\DateTime
  {
    if (null === $dateTime) {
      return null;
    }

    if ($dateTime instanceof \DateTime) {
      return $dateTime;
    }

    return \DateTime::createFromInterface($dateTime);
  }
}
