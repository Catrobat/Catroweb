<?php

declare(strict_types=1);

namespace App\Studio;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioActivity;
use App\DB\Entity\Studio\StudioInvite;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\Studio\StudioProject;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\Notifications\CatroNotification;
use App\DB\Entity\User\Notifications\StudioCommentNotification;
use App\DB\Entity\User\Notifications\StudioJoinRequestNotification;
use App\DB\Entity\User\Notifications\StudioProjectNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\DB\EntityRepository\Studios\StudioActivityRepository;
use App\DB\EntityRepository\Studios\StudioInviteRepository;
use App\DB\EntityRepository\Studios\StudioJoinRequestRepository;
use App\DB\EntityRepository\Studios\StudioProjectRepository;
use App\DB\EntityRepository\Studios\StudioRepository;
use App\DB\EntityRepository\Studios\StudioUserRepository;
use App\DB\EntityRepository\User\Comment\UserCommentRepository;
use App\Storage\Images\ImageVariantGenerator;
use App\Storage\Images\ImageVariantUrlBuilder;
use App\User\Notification\NotificationManager;
use App\Utils\TimeUtils;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use OpenAPI\Server\Model\ImageVariants;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class StudioManager
{
  // No 0/O, 1/I/L: pupils copy codes from a projector. 31^10 ≈ 2^49 combinations.
  private const string INVITE_CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

  private const int INVITE_CODE_LENGTH = 10;

  public const int MAX_INVITES_PER_STUDIO = 20;

  public const string INVITE_JOINED = 'joined';

  public const string INVITE_INVALID = 'invalid';

  public const string INVITE_BANNED = 'banned';

  public const string INVITE_ALREADY_MEMBER = 'member';

  protected readonly LoggerInterface $logger;

  public function __construct(
    protected EntityManagerInterface $entity_manager,
    protected StudioRepository $studio_repository,
    protected StudioActivityRepository $studio_activity_repository,
    protected StudioProjectRepository $studio_project_repository,
    protected StudioUserRepository $studio_user_repository,
    protected UserCommentRepository $user_comment_repository,
    protected StudioJoinRequestRepository $studio_join_request_repository,
    protected ProjectRepository $program_repository,
    protected ParameterBagInterface $parameter_bag,
    protected NotificationManager $notification_manager,
    protected ImageVariantGenerator $image_variant_generator,
    protected ImageVariantUrlBuilder $image_variant_url_builder,
    protected StudioInviteRepository $studio_invite_repository,
    ?LoggerInterface $logger = null,
  ) {
    $this->logger = $logger ?? new NullLogger();
  }

  public function getStudioCoverDir(): string
  {
    /** @var string $resources_dir */
    $resources_dir = $this->parameter_bag->get('catrobat.resources.dir');

    return rtrim($resources_dir, '/').'/images/studio/';
  }

  public function getStudioCoverPublicPath(): string
  {
    return 'resources/images/studio/';
  }

  public function getCoverVariants(?Studio $studio): ?ImageVariants
  {
    $key = $studio?->getCoverAssetPath();
    if (null === $key || '' === $key) {
      return null;
    }

    return $this->image_variant_url_builder->build(
      $this->getStudioCoverDir(),
      $this->getStudioCoverPublicPath(),
      $key,
    );
  }

  public function createStudio(User $user, string $name, string $description, bool $is_public = true, bool $is_enabled = true, bool $allow_comments = true, ?UploadedFile $image_file = null): Studio
  {
    $studio = new Studio()
      ->setName($name)
      ->setDescription($description)
      ->setIsPublic($is_public)
      ->setIsEnabled($is_enabled)
      ->setAllowComments($allow_comments)
      ->setCoverAssetPath($this->storeCoverImage($image_file, $name))
      ->setCreatedOn(new \DateTime())
    ;

    $this->saveStudio($studio);
    $this->addAdminToStudio($user, $studio);

    return $studio;
  }

  public function updateStudio(Studio $studio, ?string $name, ?string $description, ?bool $is_public, ?bool $enable_comments, ?UploadedFile $image_file): Studio
  {
    $somethingChanged = false;
    if (null !== $name && $name !== $studio->getName()) {
      $studio->setName($name);
      $somethingChanged = true;
    }
    if (null !== $description && $description !== $studio->getDescription()) {
      $studio->setDescription($description);
      $somethingChanged = true;
    }
    if (null !== $is_public && $is_public !== $studio->isIsPublic()) {
      $studio->setIsPublic($is_public);
      $somethingChanged = true;
    }
    if (null !== $enable_comments && $enable_comments !== $studio->isAllowComments()) {
      $studio->setAllowComments($enable_comments);
      $somethingChanged = true;
    }
    if ($image_file instanceof UploadedFile) {
      $old_cover = $studio->getCoverAssetPath();
      $cover_name = $this->storeCoverImage($image_file, $studio->getName());
      $studio->setCoverAssetPath($cover_name);
      $this->deleteCoverImage($old_cover);
      $somethingChanged = true;
    }

    return $somethingChanged ? $this->saveStudio($studio->setUpdatedOn(new \DateTime())) : $studio;
  }

  /**
   * @param bool $flush false leaves the insert to the caller's flush, so both rows are written or neither
   */
  protected function createActivity(User $user, Studio $studio, string $type, bool $flush = true): StudioActivity
  {
    $activity = new StudioActivity()
      ->setStudio($studio)
      ->setType($type)
      ->setUser($user)
      ->setCreatedOn(new \DateTime())
    ;

    $this->entity_manager->persist($activity);
    if ($flush) {
      $this->entity_manager->flush();
    }

    return $activity;
  }

  protected function createStudioUser(User $user, Studio $studio, StudioActivity $activity, string $role, string $status = StudioUser::STATUS_ACTIVE): StudioUser
  {
    $studioUser = new StudioUser()
      ->setStudio($studio)
      ->setActivity($activity)
      ->setUser($user)
      ->setRole($role)
      ->setStatus($status)
      ->setCreatedOn(new \DateTime())
    ;

    $this->entity_manager->persist($studioUser);
    $this->entity_manager->flush();

    return $studioUser;
  }

  protected function createStudioComment(User $user, Studio $studio, StudioActivity $activity, string $text, string $parent_id): UserComment
  {
    $username = $user->getUsername();
    if (null === $username) {
      throw new \LogicException('Studio comment author must have a username.');
    }

    $comment = new UserComment()
      ->setStudio($studio)
      ->setActivity($activity)
      ->setText($text)
      ->setUser($user)
      ->setUploadDate(new \DateTime())
      ->setUsername($username)
      ->setParentId('' !== $parent_id ? $parent_id : null)
    ;

    $this->entity_manager->persist($comment);
    $this->entity_manager->flush();

    return $comment;
  }

  protected function createStudioProgram(User $user, Studio $studio, StudioActivity $activity, Project $project): StudioProject
  {
    $studioProject = new StudioProject()
      ->setStudio($studio)
      ->setActivity($activity)
      ->setUser($user)
      ->setProject($project)
      ->setCreatedOn(new \DateTime())
    ;

    $this->entity_manager->persist($studioProject);
    $this->entity_manager->flush();

    return $studioProject;
  }

  /**
   * @throws UniqueConstraintViolationException if a parallel request added the user first; the entity manager is closed then
   */
  public function addUserToStudio(User $admin, Studio $studio, User $newUser, string $role = StudioUser::ROLE_MEMBER): ?StudioUser
  {
    if (($this->isUserInStudio($admin, $studio) && $this->isUserAStudioAdmin($admin, $studio))
      && (null === $this->findStudioUser($newUser, $studio) && StudioUser::ROLE_ADMIN !== $role)) {
      $activity = $this->createActivity($newUser, $studio, StudioActivity::TYPE_USER, false);

      return $this->createStudioUser($newUser, $studio, $activity, $role);
    }

    return null;
  }

  public function addAdminToStudio(User $admin, Studio $studio, string $role = StudioUser::ROLE_ADMIN): ?StudioUser
  {
    if (null === $this->findStudioUser($admin, $studio) && StudioUser::ROLE_ADMIN === $role) {
      $activity = $this->createActivity($admin, $studio, StudioActivity::TYPE_USER);

      return $this->createStudioUser($admin, $studio, $activity, $role);
    }

    return null;
  }

  public function addCommentToStudio(User $user, Studio $studio, string $comment_text, string $parent_id = ''): ?UserComment
  {
    if (!$this->isUserInStudio($user, $studio)) {
      return null;
    }

    $activity = $this->createActivity($user, $studio, StudioActivity::TYPE_COMMENT);
    $comment = $this->createStudioComment($user, $studio, $activity, $comment_text, $parent_id);

    $this->notifyStudioMembers($studio, $user, fn (User $member) => new StudioCommentNotification($member, $studio, $user));

    return $comment;
  }

  /**
   * @throws UniqueConstraintViolationException if a parallel request added the project first; the entity manager is closed then
   */
  public function addProjectToStudio(User $user, Studio $studio, Project $project): ?StudioProject
  {
    if (!$this->isUserInStudio($user, $studio)) {
      return null;
    }

    $activity = $this->createActivity($user, $studio, StudioActivity::TYPE_PROJECT, false);
    $studioProgram = $this->createStudioProgram($user, $studio, $activity, $project);

    // The notification shows the project's name: the members must not hear about one they can't open.
    $this->notifyStudioMembers($studio, $user, fn (User $member) => StudioProjectRepository::isVisibleTo($project, $member)
      ? new StudioProjectNotification($member, $studio, $user, $project)
      : null);

    return $studioProgram;
  }

  public function changeStudio(User $user, Studio $studio): ?Studio
  {
    if ($this->isUserAStudioAdmin($user, $studio)) {
      return $this->saveStudio($studio);
    }

    return null;
  }

  public function changeStudioUserStatus(User $admin, Studio $studio, User $user_to_change, string $status): ?StudioUser
  {
    if (!$this->isUserInStudio($admin, $studio) || !$this->isUserAStudioAdmin($admin, $studio)) {
      return null;
    }

    $studioUser = $this->findStudioUser($user_to_change, $studio);
    if (is_null($studioUser)) {
      return null;
    }

    $studioUser->setUpdatedOn(new \DateTime('now'));
    $studioUser->setStatus($status);

    $this->entity_manager->persist($studioUser);
    $this->entity_manager->flush();

    return $studioUser;
  }

  public function unbanStudioUser(User $admin, Studio $studio, User $target): bool
  {
    if (true !== $this->findStudioUser($admin, $studio)?->isAdmin()) {
      return false;
    }

    $studio_user = $this->findStudioUser($target, $studio);
    if (!$studio_user instanceof StudioUser || StudioUser::STATUS_BANNED !== $studio_user->getStatus()) {
      return false;
    }

    // Remove the ban without restoring membership or the previous admin role.
    $this->entity_manager->remove($studio_user);
    $this->entity_manager->flush();

    return true;
  }

  public function changeStudioUserRole(User $admin, Studio $studio, User $user_to_change, string $role): ?StudioUser
  {
    if (!$this->isUserInStudio($admin, $studio) || !$this->isUserAStudioAdmin($admin, $studio)) {
      return null;
    }

    $studioUser = $this->findStudioUser($user_to_change, $studio);
    if (is_null($studioUser)) {
      return null;
    }

    $studioUser->setUpdatedOn(new \DateTime('now'));
    $studioUser->setRole($role);

    $this->entity_manager->persist($studioUser);
    $this->entity_manager->flush();

    return $studioUser;
  }

  public function editStudioComment(User $user, string $comment_id, string $comment_text): ?UserComment
  {
    $studioComment = $this->findStudioCommentById($comment_id);
    if (!$studioComment instanceof UserComment) {
      return null;
    }

    $studio = $studioComment->getStudio();
    $author = $studioComment->getUser();
    if (!$studio instanceof Studio || !$author instanceof User) {
      return null;
    }

    if ($this->isUserInStudio($user, $studio) && $user->getUsername() === $author->getUserIdentifier()) {
      $studioComment->setText($comment_text);
      $this->entity_manager->persist($studioComment);
      $this->entity_manager->flush();

      return $studioComment;
    }

    return null;
  }

  public function deleteUserFromStudio(User $admin, Studio $studio, User $user_to_remove): void
  {
    $studio_user = $this->findStudioUser($user_to_remove, $studio);
    // A banned user must not delete their own row: that would lift the ban.
    if (!is_null($studio_user) && ($this->isUserAStudioAdmin($admin, $studio) || ($admin === $user_to_remove && $studio_user->isActive()))) {
      $this->entity_manager->remove($studio_user);
      $this->entity_manager->flush();
    }
  }

  public function deleteCommentFromStudio(User $user, string $comment_id): void
  {
    $comment = $this->findStudioCommentById($comment_id);
    if (!$comment instanceof UserComment) {
      return;
    }

    $studio = $comment->getStudio();
    if (!$studio instanceof Studio || !$this->isUserInStudio($user, $studio)) {
      return;
    }

    $author = $comment->getUser();
    $isAuthor = $author instanceof User && $user->getUsername() === $author->getUserIdentifier();
    if ($isAuthor || $this->isUserAStudioAdmin($user, $studio)) {
      $replies = $this->user_comment_repository->findCommentReplies($comment_id);
      foreach ($replies as $reply) {
        $this->entity_manager->remove($reply);
      }

      $this->entity_manager->remove($comment);
      $this->entity_manager->flush();
    }
  }

  public function deleteProjectFromStudio(User $user, Studio $studio, Project $project): void
  {
    $studio_project = $this->findStudioProject($studio, $project);
    if (!$studio_project instanceof StudioProject) {
      return;
    }

    // The owner may take their project out even after leaving the studio.
    if ($this->isUserAStudioAdmin($user, $studio) || $project->getUser()?->getId() === $user->getId()) {
      $this->entity_manager->remove($studio_project);
      $this->entity_manager->flush();
    }
  }

  public function deleteStudio(Studio $studio, User $user): void
  {
    if ($this->isUserAStudioAdmin($user, $studio)) {
      $cover = $studio->getCoverAssetPath();
      $this->entity_manager->remove($studio);
      $this->entity_manager->flush();
      try {
        $this->deleteCoverImage($cover); // after the row: a failed flush must not leave a studio without its cover
      } catch (\Throwable $e) {
        // The studio is gone: an orphaned cover file must not turn the deletion into an error response.
        $this->logger->warning('Could not delete the cover {key} of deleted studio: {error}', ['key' => $cover, 'error' => $e->getMessage()]);
      }
    }
  }

  /**
   * Stores the uploaded cover image as the full AVIF/WebP × thumb/card/detail
   * variant set on disk. Returns the shared basename ("cover key") that is
   * persisted on the studio entity (e.g. `1719830000-my-studio`). Concrete
   * files live under `public/resources/images/studio/{basename}-{variant}@{dpr}x.{format}`.
   *
   * @throws \Exception
   */
  public function storeCoverImage(?UploadedFile $image_file, string $name): ?string
  {
    if (!$image_file instanceof UploadedFile) {
      return null;
    }

    $safe_name = str_replace(' ', '-', $name);
    $safe_name = preg_replace('/[^a-zA-Z0-9_-]/', '', $safe_name) ?: 'studio';
    $basename = TimeUtils::getTimestamp().'-'.$safe_name;

    // The uploaded tmp file can be moved by the generator's internal
    // read, so copy its contents to a stable path first. This also shields
    // the studio creation flow from Imagick/libheif availability quirks in
    // some environments.
    $studio_dir = $this->getStudioCoverDir();
    $source_copy = rtrim($studio_dir, '/').'/'.$basename.'.src';
    $image_file->move($studio_dir, $basename.'.src');

    try {
      $this->image_variant_generator->generate($source_copy, $studio_dir, $basename);
    } catch (\Throwable $e) {
      // Variant generation must not block studio creation — the key is
      // still persisted, the URL builder returns null URLs for any variant
      // that is missing on disk, and the client falls back to the default
      // thumbnail. A warning makes the failure observable.
      $this->logger->warning('Studio cover variant generation failed for {key}: {error}', [
        'key' => $basename,
        'error' => $e->getMessage(),
        'exception' => $e,
      ]);
    } finally {
      if (is_file($source_copy)) {
        @unlink($source_copy);
      }
    }

    return $basename;
  }

  public function deleteCoverImage(?string $cover_key): bool
  {
    if (null === $cover_key || '' === $cover_key) {
      return false;
    }

    $this->image_variant_generator->remove($this->getStudioCoverDir(), $cover_key);

    return true;
  }

  public function findStudioById(string $studio_id): ?Studio
  {
    return $this->studio_repository->findStudioById($studio_id);
  }

  public function findStudioByName(string $studio_name): ?Studio
  {
    return $this->studio_repository->findStudioByName($studio_name);
  }

  public function findAllStudiosWithUsersAndProjectsCount(): array
  {
    return $this->studio_repository->findAllStudiosWithUsersAndProjectsCount();
  }

  public function findStudiosWithUserContext(?User $user): array
  {
    return $this->studio_repository->findStudiosWithUserContext($user);
  }

  public function findAllStudioActivities(Studio $studio): array
  {
    return $this->studio_activity_repository->findAllStudioActivities($studio);
  }

  public function findAllStudioActivitiesCombined(Studio $studio): array
  {
    return $this->studio_activity_repository->findAllStudioActivitiesCombined($studio);
  }

  public function countStudioActivities(?Studio $studio): int
  {
    if (!$studio instanceof Studio) {
      return 0;
    }

    return $this->studio_activity_repository->countStudioActivities($studio);
  }

  /**
   * Batch-load all four counts (users, projects, activities, comments) for a set
   * of studios in only 4 queries total, regardless of the number of studios.
   *
   * @param string[] $studioIds
   *
   * @return array{users: array<string, int>, projects: array<string, int>, activities: array<string, int>, comments: array<string, int>}
   */
  public function countStudioStatsBatch(array $studioIds, ?User $viewer = null): array
  {
    return [
      'users' => $this->studio_user_repository->countStudioUsersBatch($studioIds),
      'projects' => $this->studio_project_repository->countStudioProjectsBatch($studioIds, $viewer),
      'activities' => $this->studio_activity_repository->countStudioActivitiesBatch($studioIds),
      'comments' => $this->user_comment_repository->countStudioCommentsBatch($studioIds),
    ];
  }

  /**
   * @param string[] $studio_ids
   *
   * @return array{memberships: array<string, StudioUser>, requests: array<string, StudioJoinRequest>, pending_counts: array<string, int>}
   */
  public function findStudioUserContextBatch(array $studio_ids, User $user): array
  {
    $context = ['memberships' => [], 'requests' => [], 'pending_counts' => []];
    if ([] === $studio_ids) {
      return $context;
    }

    $admin_studio_ids = [];
    foreach ($this->studio_user_repository->findBy(['studio' => $studio_ids, 'user' => $user]) as $membership) {
      $id = $membership->getStudio()->getId() ?? '';
      $context['memberships'][$id] = $membership;
      if ($membership->isActive() && StudioUser::ROLE_ADMIN === $membership->getRole()) {
        $admin_studio_ids[] = $id;
      }
    }
    foreach ($this->studio_join_request_repository->findBy(['studio' => $studio_ids, 'user' => $user]) as $request) {
      $id = $request->getStudio()?->getId() ?? '';
      $context['requests'][$id] = $request;
    }
    $context['pending_counts'] = $this->studio_join_request_repository->countPendingJoinRequestsBatch($admin_studio_ids);

    return $context;
  }

  public function countPendingJoinRequests(Studio $studio): int
  {
    return $this->studio_join_request_repository->count(['studio' => $studio, 'status' => StudioJoinRequest::STATUS_PENDING]);
  }

  public function getStudioAdmin(Studio $studio): ?StudioUser
  {
    return $this->studio_user_repository->findStudioAdmin($studio);
  }

  public function findStudioUser(?User $user, Studio $studio): ?StudioUser
  {
    return $this->studio_user_repository->findStudioUser($user, $studio);
  }

  public function countStudioUsers(?Studio $studio): int
  {
    return $this->studio_user_repository->countStudioUsers($studio);
  }

  public function countStudioAdmins(Studio $studio): int
  {
    return $this->studio_user_repository->countStudioAdmins($studio);
  }

  public function getStudioUserRole(?User $user, Studio $studio): ?string
  {
    $studio_user = $this->findStudioUser($user, $studio);
    if (is_null($studio_user) || !$studio_user->isActive()) {
      return null;
    }

    return $studio_user->getRole();
  }

  public function getStudioUserStatus(User $user, Studio $studio): ?string
  {
    $studioUser = $this->findStudioUser($user, $studio);
    if (is_null($studioUser)) {
      return null;
    }

    return $studioUser->getStatus();
  }

  public function findAllStudioUsers(?Studio $studio): array
  {
    return $this->studio_user_repository->findAllStudioUsers($studio);
  }

  public function findAllStudioComments(Studio $studio): array
  {
    return $this->user_comment_repository->findAllStudioComments($studio);
  }

  public function countStudioComments(?Studio $studio): int
  {
    return $this->user_comment_repository->countStudioComments($studio);
  }

  public function findStudioCommentById(string $comment_id): ?UserComment
  {
    return $this->user_comment_repository->findStudioCommentById($comment_id);
  }

  public function findCommentReplies(string $comment_id): array
  {
    return $this->user_comment_repository->findCommentReplies($comment_id);
  }

  public function countCommentReplies(string $comment_id): int
  {
    return $this->user_comment_repository->countCommentReplies($comment_id);
  }

  public function findAllStudioProjects(Studio $studio): array
  {
    return $this->studio_project_repository->findAllStudioProjects($studio);
  }

  public function findStudioProject(Studio $studio, Project $project): ?StudioProject
  {
    return $this->studio_project_repository->findStudioProject($studio, $project);
  }

  /**
   * Counts what the studio project list shows this viewer.
   */
  public function countStudioProjects(?Studio $studio, ?User $viewer = null): int
  {
    return $this->studio_project_repository->countStudioProjects($studio, $viewer);
  }

  public function countStudioUserProjects(?Studio $studio, ?User $user): int
  {
    return $this->studio_project_repository->countStudioUserProjects($studio, $user);
  }

  public function isUserInStudio(User $user, Studio $studio): bool
  {
    return true === $this->findStudioUser($user, $studio)?->isActive();
  }

  public function isUserAStudioAdmin(User $user, Studio $studio): bool
  {
    return StudioUser::ROLE_ADMIN === $this->getStudioUserRole($user, $studio);
  }

  /**
   * @throws ORMException
   */
  public function saveStudio(Studio $studio): Studio
  {
    $this->entity_manager->persist($studio);
    $this->entity_manager->flush();
    $this->entity_manager->refresh($studio);

    return $studio;
  }

  public function removeJoinRequest(StudioJoinRequest $joinRequest): void
  {
    $joinRequestId = $joinRequest->getId();
    if (null !== $joinRequestId) {
      $this->studio_join_request_repository->deleteJoinRequestById($joinRequestId);
    }
  }

  public function findJoinRequestByUserAndStudio(User $user, Studio $studio): ?StudioJoinRequest
  {
    return $this->studio_join_request_repository->findJoinRequestByUserAndStudio($user, $studio);
  }

  /**
   * For a user who is not a member. A pending or declined request is kept as it is; an approved one is left over from an
   * earlier membership (a lifted ban ends it), so it is pending again.
   *
   * @throws ORMException
   * @throws UniqueConstraintViolationException if a parallel request added a join request first; the entity manager is closed then
   */
  public function setJoinRequest(User $user, Studio $studio, string $status): ?StudioJoinRequest
  {
    $joinRequest = $this->findJoinRequestByUserAndStudio($user, $studio);
    if (in_array($joinRequest?->getStatus(), [StudioJoinRequest::STATUS_PENDING, StudioJoinRequest::STATUS_DECLINED], true)) {
      return null;
    }

    if (null === $joinRequest) {
      $joinRequest = new StudioJoinRequest();
      $joinRequest->setUser($user);
      $joinRequest->setStudio($studio);
    } else {
      $joinRequest->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
    }

    $joinRequest->setStatus($status);
    $this->entity_manager->persist($joinRequest);
    $this->entity_manager->flush();
    $this->entity_manager->refresh($joinRequest);

    return $joinRequest;
  }

  public function findPendingJoinRequests(Studio $studio): array
  {
    return $this->studio_join_request_repository->findPendingJoinRequests($studio);
  }

  public function findApprovedJoinRequests(Studio $studio): array
  {
    return $this->studio_join_request_repository->findApprovedJoinRequests($studio);
  }

  public function findDeclinedJoinRequests(Studio $studio): array
  {
    return $this->studio_join_request_repository->findDeclinedJoinRequests($studio);
  }

  public function findJoinRequestById(string $joinRequestId): ?StudioJoinRequest
  {
    return $this->studio_join_request_repository->findJoinRequestById($joinRequestId);
  }

  /**
   * @throws ORMException
   */
  public function updateJoinRequests(StudioJoinRequest $joinRequest, string $switchValue, User $user, User $admin, Studio $studio): StudioJoinRequest
  {
    if ('pending' === $joinRequest->getStatus() && '1' === $switchValue) {
      $joinRequest->setStatus('approved');
      $this->addUserToStudio($admin, $studio, $user);
      $this->notification_manager->addNotification(new StudioJoinRequestNotification($user, $studio, $admin, 'accepted'));
    } elseif ('pending' === $joinRequest->getStatus() && '0' === $switchValue) {
      $joinRequest->setStatus('declined');
      $this->notification_manager->addNotification(new StudioJoinRequestNotification($user, $studio, $admin, 'declined'));
    } elseif ('declined' === $joinRequest->getStatus() && '0' === $switchValue) {
      $joinRequest->setStatus('approved');
      $this->addUserToStudio($admin, $studio, $user);
      $this->notification_manager->addNotification(new StudioJoinRequestNotification($user, $studio, $admin, 'accepted'));
    }

    $this->entity_manager->persist($joinRequest);
    $this->entity_manager->flush();
    $this->entity_manager->refresh($joinRequest);

    return $joinRequest;
  }

  /**
   * @return StudioInvite[]
   */
  public function findStudioInvites(Studio $studio): array
  {
    return $this->studio_invite_repository->findByStudio($studio);
  }

  public function createStudioInvite(User $admin, Studio $studio, ?int $max_uses, ?\DateTime $expires_at): ?StudioInvite
  {
    if (!$this->isUserAStudioAdmin($admin, $studio)
      // Expired and used-up codes don't count against the cap, so admins aren't stuck until they revoke them.
      || count(array_filter($this->studio_invite_repository->findByStudio($studio), static fn (StudioInvite $i): bool => $i->isUsable())) >= self::MAX_INVITES_PER_STUDIO) {
      return null;
    }

    do {
      $code = '';
      for ($i = 0; $i < self::INVITE_CODE_LENGTH; ++$i) {
        $code .= self::INVITE_CODE_ALPHABET[random_int(0, strlen(self::INVITE_CODE_ALPHABET) - 1)];
      }
    } while ($this->studio_invite_repository->findOneByCode($code) instanceof StudioInvite);

    $invite = new StudioInvite($studio, $code, $admin, $max_uses, $expires_at);
    $this->entity_manager->persist($invite);
    $this->entity_manager->flush();

    return $invite;
  }

  public function revokeStudioInvite(StudioInvite $invite): void
  {
    $this->entity_manager->remove($invite);
    $this->entity_manager->flush();
  }

  /**
   * Unknown, revoked, expired and used-up codes all come back as null, so a caller cannot tell them apart.
   */
  public function findUsableStudioInvite(string $code): ?StudioInvite
  {
    $code = strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');
    if ('' === $code) {
      return null;
    }

    $invite = $this->studio_invite_repository->findOneByCode($code);
    if (!$invite instanceof StudioInvite || !$invite->isUsable()) {
      return null;
    }

    $studio = $invite->getStudio();

    return $studio->isIsEnabled() && !$studio->getAutoHidden() ? $invite : null;
  }

  /**
   * Adds the user as member without an approval step. A banned user stays out: the ban row is kept.
   *
   * @return string one of the INVITE_JOINED/INVALID/BANNED/ALREADY_MEMBER constants
   */
  public function joinStudioWithInvite(User $user, StudioInvite $invite): string
  {
    $studio = $invite->getStudio();
    $studio_user = $this->findStudioUser($user, $studio);
    if ($studio_user instanceof StudioUser) {
      return $studio_user->isActive() ? self::INVITE_ALREADY_MEMBER : self::INVITE_BANNED;
    }

    try {
      $joined = $this->entity_manager->wrapInTransaction(function () use ($user, $studio, $invite): bool {
        if (!$this->studio_invite_repository->consumeUse($invite)) {
          return false;
        }

        $activity = $this->createActivity($user, $studio, StudioActivity::TYPE_USER);
        $this->createStudioUser($user, $studio, $activity, StudioUser::ROLE_MEMBER);

        return true;
      });
    } catch (UniqueConstraintViolationException) {
      // A parallel request added the user first. The rollback also gave the invite use back.
      return self::INVITE_ALREADY_MEMBER;
    }

    if (!$joined) {
      // The last use may have gone to a parallel request of this same user.
      return $this->isUserInStudio($user, $studio) ? self::INVITE_ALREADY_MEMBER : self::INVITE_INVALID;
    }

    $join_request = $this->findJoinRequestByUserAndStudio($user, $studio);
    if ($join_request instanceof StudioJoinRequest) {
      $this->removeJoinRequest($join_request);
    }

    return self::INVITE_JOINED;
  }

  public function getUserProjects(User $user): array
  {
    $user_id = $user->getId();
    if (null === $user_id) {
      throw new \LogicException('Cannot load projects for a user without an ID.');
    }

    return $this->program_repository->getProjectByUserID($user_id);
  }

  public function getProjectByID(string $projectID): ?Project
  {
    return current($this->program_repository->getProjectByID($projectID)) ?: null;
  }

  public function findOneByName(string $programName): ?Project
  {
    return $this->program_repository->findOneByName($programName);
  }

  /**
   * Notify all active studio members except the actor.
   *
   * @param \Closure(User): ?CatroNotification $notificationFactory null: this member is not notified
   */
  protected function notifyStudioMembers(Studio $studio, User $actor, \Closure $notificationFactory): void
  {
    $studioUsers = $this->studio_user_repository->findAllStudioUsers($studio);

    $notifications = [];
    foreach ($studioUsers as $studioUser) {
      $member = $studioUser->getUser();
      if ($member->getId() === $actor->getId()) {
        continue;
      }

      $notifications[] = $notificationFactory($member);
    }

    $notifications = array_filter($notifications);
    if ([] !== $notifications) {
      $this->notification_manager->addNotifications($notifications);
    }
  }
}
