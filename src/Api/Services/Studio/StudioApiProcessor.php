<?php

declare(strict_types=1);

namespace App\Api\Services\Studio;

use App\Api\Services\Base\AbstractApiProcessor;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioInvite;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use App\DB\Enum\ContentType;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\Project\ProjectManager;
use App\Studio\StudioManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

class StudioApiProcessor extends AbstractApiProcessor
{
  public const string JOIN_OK = 'joined';
  public const string JOIN_CONFLICT = 'conflict';
  public const string JOIN_NO_ADMIN = 'no_admin';

  public function __construct(
    private readonly StudioManager $studio_manager,
    private readonly ProjectManager $project_manager,
    private readonly TextSanitizer $textSanitizer,
    private readonly AutoModerationService $auto_moderation,
  ) {
  }

  /**
   * Runs before validation: redaction can make a text longer and stripping invisible characters can make it empty, so
   * the limits are checked on what gets stored.
   *
   * A text over twice its limit is returned as it is and fails validation: sanitizing costs more than linear time, so
   * it must not run on arbitrarily large input. Such a text could only fit once redacted if it is mostly links, which
   * are rejected rather than shortened to "[link removed]".
   */
  public function sanitizeText(?string $text, int $max_length): ?string
  {
    if (null === $text || TextSanitizer::isTooLongToSanitize($text, $max_length)) {
      return $text;
    }

    return $this->textSanitizer->sanitize($text);
  }

  /**
   * Expects a name and description from sanitizeText().
   */
  public function create(User $user, string $name, string $description, bool $is_public, bool $enable_comments, ?UploadedFile $image_file): Studio
  {
    $studio = $this->studio_manager->createStudio(
      $user,
      $name,
      $description,
      $is_public,
      true,
      $enable_comments,
      $image_file
    );
    $this->moderate($studio, true, null !== $image_file);

    return $studio;
  }

  /**
   * Expects a name and description from sanitizeText().
   */
  public function update(Studio $studio, ?string $name, ?string $description, ?bool $is_public, ?bool $enable_comments, ?UploadedFile $image_file): Studio
  {
    $studio = $this->studio_manager->updateStudio(
      $studio,
      $name,
      $description,
      $is_public,
      $enable_comments,
      $image_file
    );
    $this->moderate($studio, null !== $name || null !== $description, null !== $image_file);

    return $studio;
  }

  /** Adults-only texts hide the studio for review; a new cover is scanned on the default worker. */
  private function moderate(Studio $studio, bool $text_changed, bool $cover_changed): void
  {
    $id = (string) $studio->getId();
    if ($text_changed) {
      $this->auto_moderation->flagAgeSignal(ContentType::Studio, $id, name: $studio->getName(), description: $studio->getDescription());
    }

    if ($cover_changed) {
      $this->auto_moderation->queueImageScan(ContentType::Studio, $id);
    }
  }

  public function deleteStudio(Studio $studio, User $user): void
  {
    $this->studio_manager->deleteStudio($studio, $user);
  }

  /**
   * @return string one of self::JOIN_* constants
   */
  public function joinStudio(User $user, Studio $studio): string
  {
    if ($studio->isIsPublic()) {
      $admin = $this->studio_manager->getStudioAdmin($studio);
      if (!$admin instanceof StudioUser) {
        return self::JOIN_NO_ADMIN;
      }
      $member = $this->studio_manager->addUserToStudio($admin->getUser(), $studio, $user);

      // A request from while the studio was private is obsolete once the user is a member.
      $joinRequest = $member instanceof StudioUser ? $this->studio_manager->findJoinRequestByUserAndStudio($user, $studio) : null;
      if (null !== $joinRequest) {
        $this->studio_manager->removeJoinRequest($joinRequest);
      }
    } elseif (null === $this->studio_manager->setJoinRequest($user, $studio, StudioJoinRequest::STATUS_PENDING)) {
      return self::JOIN_CONFLICT;
    }

    return self::JOIN_OK;
  }

  public function createInvite(User $admin, Studio $studio, ?int $max_uses, ?\DateTime $expires_at): ?StudioInvite
  {
    return $this->studio_manager->createStudioInvite($admin, $studio, $max_uses, $expires_at);
  }

  public function revokeInvite(StudioInvite $invite): void
  {
    $this->studio_manager->revokeStudioInvite($invite);
  }

  public function joinStudioWithInvite(User $user, StudioInvite $invite): string
  {
    return $this->studio_manager->joinStudioWithInvite($user, $invite);
  }

  public function leaveStudio(User $user, Studio $studio): void
  {
    $this->studio_manager->deleteUserFromStudio($user, $studio, $user);

    $joinRequest = $this->studio_manager->findJoinRequestByUserAndStudio($user, $studio);
    if (null !== $joinRequest) {
      $this->studio_manager->removeJoinRequest($joinRequest);
    }
  }

  public function cancelPendingJoinRequest(User $user, Studio $studio, int &$responseCode): void
  {
    $joinRequest = $this->studio_manager->findJoinRequestByUserAndStudio($user, $studio);
    if (null !== $joinRequest && StudioJoinRequest::STATUS_PENDING === $joinRequest->getStatus()) {
      $this->studio_manager->removeJoinRequest($joinRequest);
      $responseCode = Response::HTTP_NO_CONTENT;
    } else {
      $responseCode = Response::HTTP_NOT_FOUND;
    }
  }

  /**
   * Splits the projects into those that can be added and those that are refused, without adding any. A repeated id is
   * addable once.
   *
   * @param string[] $project_ids
   *
   * @return array{addable: string[], failed: array<array{project_id: string, reason: string}>}
   */
  public function checkProjects(User $user, Studio $studio, array $project_ids): array
  {
    $addable = [];
    $failed = [];

    foreach ($project_ids as $project_id) {
      $project = in_array($project_id, $addable, true) ? 'conflict' : $this->findAddableProject($user, $studio, $project_id);
      if ($project instanceof Project) {
        $addable[] = $project_id;
      } else {
        $failed[] = ['project_id' => $project_id, 'reason' => $project];
      }
    }

    return ['addable' => $addable, 'failed' => $failed];
  }

  /**
   * @param string[] $project_ids
   *
   * @return array{added: string[], failed: array<array{project_id: string, reason: string}>}
   */
  public function addProjects(User $user, Studio $studio, array $project_ids): array
  {
    $added = [];
    $failed = [];
    $em_closed = false;

    foreach ($project_ids as $project_id) {
      if ($em_closed) {
        $failed[] = ['project_id' => $project_id, 'reason' => 'error'];
        continue;
      }

      $result = $this->addProjectResult($user, $studio, $project_id, $em_closed);
      if ('ok' === $result) {
        $added[] = $project_id;
      } else {
        $failed[] = ['project_id' => $project_id, 'reason' => $result];
      }
    }

    return ['added' => $added, 'failed' => $failed];
  }

  /**
   * @return string 'ok'|'not_found'|'conflict'|'forbidden'
   */
  public function addProject(User $user, Studio $studio, string $project_id): string
  {
    return $this->addProjectResult($user, $studio, $project_id);
  }

  /**
   * @return string 'ok'|'not_found'|'conflict'|'forbidden'
   */
  private function addProjectResult(User $user, Studio $studio, string $project_id, bool &$em_closed = false): string
  {
    $project = $this->findAddableProject($user, $studio, $project_id);
    if (!$project instanceof Project) {
      return $project;
    }

    try {
      if (null === $this->studio_manager->addProjectToStudio($user, $studio, $project)) {
        return 'forbidden';
      }
    } catch (UniqueConstraintViolationException) {
      // A parallel request added the project between the check above and the insert.
      $em_closed = true;

      return 'conflict';
    }

    return 'ok';
  }

  /**
   * @return Project|string the project, or why it can't be added: 'not_found'|'conflict'
   */
  private function findAddableProject(User $user, Studio $studio, string $project_id): Project|string
  {
    $project = $this->project_manager->find($project_id);
    if (!$project instanceof Project) {
      return 'not_found';
    }

    // Someone else's hidden or private project must not be published through a studio.
    $is_own = $project->getUser()?->getId() === $user->getId();
    if (!$is_own && (!$project->isVisible() || $project->getAutoHidden() || $project->getPrivate())) {
      return 'not_found';
    }

    return null === $this->studio_manager->findStudioProject($studio, $project) ? $project : 'conflict';
  }

  /**
   * @return string 'ok'|'not_found'|'forbidden'
   */
  public function removeProject(User $user, Studio $studio, string $project_id): string
  {
    $project = $this->project_manager->find($project_id);
    $isOwner = $project instanceof Project && $project->getUser()?->getId() === $user->getId();
    // Only members and the project's owner may learn whether a project is in the studio.
    if (!$isOwner && !$this->studio_manager->isUserInStudio($user, $studio)) {
      return 'forbidden';
    }

    if (!$project instanceof Project || null === $this->studio_manager->findStudioProject($studio, $project)) {
      return 'not_found';
    }

    if (!$isOwner && !$this->studio_manager->isUserAStudioAdmin($user, $studio)) {
      return 'forbidden';
    }

    $this->studio_manager->deleteProjectFromStudio($user, $studio, $project);

    return 'ok';
  }

  public function promoteMember(User $admin, Studio $studio, User $target): ?StudioUser
  {
    return $this->studio_manager->changeStudioUserRole($admin, $studio, $target, StudioUser::ROLE_ADMIN);
  }

  public function demoteMember(User $admin, Studio $studio, User $target): ?StudioUser
  {
    if ($this->studio_manager->countStudioAdmins($studio) <= 1) {
      return null;
    }

    return $this->studio_manager->changeStudioUserRole($admin, $studio, $target, StudioUser::ROLE_MEMBER);
  }

  public function banMember(User $admin, Studio $studio, User $target): ?StudioUser
  {
    // A ban must never leave the studio without an active admin.
    if ($admin->getId() === $target->getId()) {
      return null;
    }
    $target_studio_user = $this->studio_manager->findStudioUser($target, $studio);
    if (true === $target_studio_user?->isAdmin() && $this->studio_manager->countStudioAdmins($studio) <= 1) {
      return null;
    }

    $result = $this->studio_manager->changeStudioUserStatus($admin, $studio, $target, StudioUser::STATUS_BANNED);
    if ($result instanceof StudioUser && StudioUser::STATUS_BANNED === $result->getStatus()) {
      return $result;
    }

    return null;
  }

  public function unbanMember(User $admin, Studio $studio, User $target): bool
  {
    return $this->studio_manager->unbanStudioUser($admin, $studio, $target);
  }

  /**
   * Expects a text from sanitizeText().
   */
  public function addComment(User $user, Studio $studio, string $text, string $parent_id): ?UserComment
  {
    return $this->studio_manager->addCommentToStudio($user, $studio, $text, $parent_id);
  }

  public function deleteComment(User $user, string $comment_id): void
  {
    $this->studio_manager->deleteCommentFromStudio($user, $comment_id);
  }

  public function acceptJoinRequest(User $admin, Studio $studio, StudioJoinRequest $joinRequest): void
  {
    $requestUser = $joinRequest->getUser();
    if (null === $requestUser) {
      return;
    }

    $this->studio_manager->updateJoinRequests($joinRequest, '1', $requestUser, $admin, $studio);
  }

  public function declineJoinRequest(User $admin, StudioJoinRequest $joinRequest): void
  {
    $requestUser = $joinRequest->getUser();
    $requestStudio = $joinRequest->getStudio();
    if (null === $requestUser || null === $requestStudio) {
      return;
    }

    $this->studio_manager->updateJoinRequests($joinRequest, '0', $requestUser, $admin, $requestStudio);
  }
}
