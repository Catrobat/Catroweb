<?php

declare(strict_types=1);

namespace App\Api;

use App\Api\Exceptions\ApiErrorResponse;
use App\Api\Services\Base\AbstractApiController;
use App\Api\Services\Base\AbstractRequestValidator;
use App\Api\Services\Studio\StudioApiFacade;
use App\Api\Services\Studio\StudioApiProcessor;
use App\Api\Services\Studio\StudioRequestValidator;
use App\Api\Traits\KeysetCursorTrait;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioInvite;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use App\Studio\StudioManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use OpenAPI\Server\Api\StudiosApiInterface;
use OpenAPI\Server\Model\StudioAddProjectRequest;
use OpenAPI\Server\Model\StudioBatchAddProjectsRequest;
use OpenAPI\Server\Model\StudioBatchAddProjectsResponse;
use OpenAPI\Server\Model\StudioBatchAddProjectsResponseFailedInner;
use OpenAPI\Server\Model\StudioCommentCreateRequest;
use OpenAPI\Server\Model\StudioInviteCreateRequest;
use OpenAPI\Server\Model\StudioJoinWithCodeRequest;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface as RateLimiterFactory;

class StudiosApi extends AbstractApiController implements StudiosApiInterface
{
  use KeysetCursorTrait;
  use RateLimitTrait;

  private const int DEFAULT_LIMIT = 20;
  private const int MAX_LIMIT = 50;

  public function __construct(
    private readonly StudioApiFacade $facade,
    private readonly RateLimiterFactory $studioCreateDailyLimiter,
    private readonly RateLimiterFactory $studioCommentBurstLimiter,
    private readonly RateLimiterFactory $studioInviteRedeemBurstLimiter,
    private readonly RateLimiterFactory $studioCommentDailyLimiter,
    private readonly RateLimiterFactory $studioJoinBurstLimiter,
    private readonly RateLimiterFactory $studioProjectAddBurstLimiter,
  ) {
  }

  #[\Override]
  public function studiosGet(string $accept_language, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $limit = $this->normalizeLimit($limit);
    $cursor_data = $this->decodeDateKeysetCursor($cursor);
    if (null === $cursor_data && null !== $cursor) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    $page = $this->facade->getLoader()->loadStudiosPage($limit, $cursor_data);
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();

    $responseCode = Response::HTTP_OK;

    return $this->facade->getResponseManager()->createStudioListResponse(
      $page['studios'],
      $page['has_more'],
      $user,
    );
  }

  #[\Override]
  public function studiosIdGet(string $id, string $accept_language, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $responseCode = Response::HTTP_OK;
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    $response = $this->facade->getResponseManager()->createStudioResponseWithUserContext($studio, $user);
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);
    $this->facade->getResponseManager()->addStudioContentLocationToHeaders($responseHeaders, $studio);

    return $response;
  }

  #[\Override]
  public function studiosPost(string $accept_language, ?string $name, ?string $description, bool $is_public, bool $enable_comments, ?UploadedFile $image_file, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();

    $name = null !== $name ? trim($name) : null;
    $name = $this->facade->getProcessor()->sanitizeText($name, StudioRequestValidator::MAX_NAME_LENGTH);
    $name = null !== $name ? trim($name) : null;
    $description = $this->facade->getProcessor()->sanitizeText($description, StudioRequestValidator::MAX_DESCRIPTION_LENGTH);
    $validation_wrapper = $this->facade->getRequestValidator()->validateCreate(
      $name,
      $description,
      $image_file,
      $accept_language
    );

    if ($validation_wrapper->hasError()) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;
      $error_response = ApiErrorResponse::createValidationModel($validation_wrapper->getErrors());
      $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $error_response);
      $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

      return $error_response;
    }

    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    // Consume the token only once the input is valid, so rejected attempts do not use up the daily limit.
    if (null === $this->checkUserRateLimit($user, $this->studioCreateDailyLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $studio = $this->facade->getProcessor()->create(
      $user,
      $name ?? '',
      $description ?? '',
      $is_public,
      $enable_comments,
      $image_file
    );

    $responseCode = Response::HTTP_CREATED;
    $response = $this->facade->getResponseManager()->createStudioResponse($studio, null, $user);
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);
    $this->facade->getResponseManager()->addStudioCreatedLocationToHeaders($responseHeaders, $studio);

    return $response;
  }

  #[\Override]
  public function studiosIdPatch(string $id, string $accept_language, ?string $name, ?string $description, ?bool $is_public, ?bool $enable_comments, ?UploadedFile $image_file, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    $studioUser = $this->facade->getLoader()->loadStudioUser($user, $studio);
    if (!$studioUser instanceof StudioUser || !$studioUser->isAdmin()) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    $name = null !== $name ? trim($name) : null;
    $name = $this->facade->getProcessor()->sanitizeText($name, StudioRequestValidator::MAX_NAME_LENGTH);
    $name = null !== $name ? trim($name) : null;
    $description = $this->facade->getProcessor()->sanitizeText($description, StudioRequestValidator::MAX_DESCRIPTION_LENGTH);
    $validation_wrapper = $this->facade->getRequestValidator()->validateUpdate(
      $studio,
      $name,
      $description,
      $image_file,
      $accept_language
    );
    if ($validation_wrapper->hasError()) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;
      $error_response = ApiErrorResponse::createValidationModel($validation_wrapper->getErrors());
      $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $error_response);
      $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

      return $error_response;
    }

    $studio = $this->facade->getProcessor()->update(
      $studio,
      $name,
      $description,
      $is_public,
      $enable_comments,
      $image_file
    );

    $responseCode = Response::HTTP_OK;
    $response = $this->facade->getResponseManager()->createStudioResponse($studio, null, $user);
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);
    $this->facade->getResponseManager()->addStudioContentLocationToHeaders($responseHeaders, $studio);

    return $response;
  }

  #[\Override]
  public function studiosIdDelete(string $id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return;
    }

    $studioUser = $this->facade->getLoader()->loadStudioUser($user, $studio);
    if (!$studioUser instanceof StudioUser || !$studioUser->isAdmin()) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    $this->facade->getProcessor()->deleteStudio($studio, $user);
    $responseCode = Response::HTTP_NO_CONTENT;
  }

  #[\Override]
  public function studiosIdMembersGet(string $id, string $accept_language, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $result = $this->loadStudioForListing($id, null, $responseCode);
    if (null === $result) {
      return null;
    }

    $cursor_data = $this->decodeDateKeysetCursor($cursor);
    if (null === $cursor_data && null !== $cursor && '' !== $cursor) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    $page = $this->facade->getLoader()->loadMembersPage($result['studio'], $this->normalizeLimit($limit), null, StudioUser::STATUS_ACTIVE, $cursor_data);

    $responseCode = Response::HTTP_OK;

    return $this->facade->getResponseManager()->createMemberListResponse(
      $page['members'],
      $page['has_more'],
      $this->facade->getAuthenticationManager()->getAuthenticatedUser(),
    );
  }

  #[\Override]
  public function studiosIdJoinPost(string $id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return;
    }

    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    $existingMember = $this->facade->getLoader()->loadStudioUserAnyStatus($user, $studio);
    if ($existingMember instanceof StudioUser) {
      $responseCode = $existingMember->isActive() ? Response::HTTP_CONFLICT : Response::HTTP_FORBIDDEN;

      return;
    }

    if (null === $this->checkUserRateLimit($user, $this->studioJoinBurstLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return;
    }

    try {
      $joinResult = $this->facade->getProcessor()->joinStudio($user, $studio);
    } catch (UniqueConstraintViolationException) {
      // A parallel request added the membership between the check above and the insert.
      $responseCode = Response::HTTP_CONFLICT;

      return;
    }

    $responseCode = match ($joinResult) {
      StudioApiProcessor::JOIN_OK => Response::HTTP_OK,
      StudioApiProcessor::JOIN_CONFLICT => Response::HTTP_CONFLICT,
      default => Response::HTTP_UNPROCESSABLE_ENTITY,
    };
  }

  #[\Override]
  public function studiosIdLeaveDelete(string $id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return;
    }

    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    $existingMember = $this->facade->getLoader()->loadStudioUser($user, $studio);
    if (!$existingMember instanceof StudioUser) {
      // Not a member — check for a pending join request to cancel
      $this->facade->getProcessor()->cancelPendingJoinRequest($user, $studio, $responseCode);

      return;
    }

    if ($existingMember->isAdmin()) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return;
    }

    $this->facade->getProcessor()->leaveStudio($user, $studio);
    $responseCode = Response::HTTP_NO_CONTENT;
  }

  #[\Override]
  public function studiosIdProjectsGet(string $id, string $accept_language, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $result = $this->loadStudioForListing($id, null, $responseCode);
    if (null === $result) {
      return null;
    }

    $cursor_data = $this->decodeDateKeysetCursor($cursor);
    if (null !== $cursor && '' !== $cursor && (null === $cursor_data || false === filter_var($cursor_data['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    $page = $this->facade->getLoader()->loadProjectsPage(
      $result['studio'],
      $this->normalizeLimit($limit),
      $cursor_data,
      $this->facade->getAuthenticationManager()->getAuthenticatedUser(),
    );

    $responseCode = Response::HTTP_OK;

    return $this->facade->getResponseManager()->createProjectListResponse(
      $page['projects'],
      $page['has_more'],
    );
  }

  #[\Override]
  public function studiosIdProjectsPost(string $id, StudioAddProjectRequest $studio_add_project_request, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return;
    }

    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    $studioUser = $this->facade->getLoader()->loadStudioUser($user, $studio);
    if (!$studioUser instanceof StudioUser) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    $project_id = $studio_add_project_request->getProjectId();
    if (null === $project_id || '' === $project_id) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return;
    }

    // A refused project is not added and costs no token, even if it could be added by now.
    $refusal = $this->facade->getProcessor()->checkProjects($user, $studio, [$project_id])['failed'][0]['reason'] ?? null;
    if (null === $refusal && null === $this->checkUserRateLimit($user, $this->studioProjectAddBurstLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return;
    }

    $result = $refusal ?? $this->facade->getProcessor()->addProject($user, $studio, $project_id);
    if ('not_found' === $result) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }
    if ('conflict' === $result) {
      $responseCode = Response::HTTP_CONFLICT;

      return;
    }
    if ('forbidden' === $result) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    $responseCode = Response::HTTP_CREATED;
  }

  #[\Override]
  public function studiosIdBatchAddProjectsPost(string $id, StudioBatchAddProjectsRequest $studio_batch_add_projects_request, string $accept_language, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $studioUser = $this->facade->getLoader()->loadStudioUser($user, $studio);
    if (!$studioUser instanceof StudioUser) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    $project_ids = $studio_batch_add_projects_request->getProjectIds();
    if (null === $project_ids || [] === $project_ids) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    // Every added project notifies every member, so a batch costs one token per project. Only the projects paid for
    // are added: refused ones cost none.
    $check = $this->facade->getProcessor()->checkProjects($user, $studio, $project_ids);
    if (!$this->studioProjectAddBurstLimiter->create($user->getId())->consume(\count($check['addable']))->isAccepted()) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $result = $this->facade->getProcessor()->addProjects($user, $studio, $check['addable']);

    $response = new StudioBatchAddProjectsResponse();
    $response->setAdded($result['added']);

    $failed_items = [];
    foreach ([...$check['failed'], ...$result['failed']] as $failure) {
      $item = new StudioBatchAddProjectsResponseFailedInner();
      $item->setProjectId($failure['project_id']);
      $item->setReason($failure['reason']);
      $failed_items[] = $item;
    }
    $response->setFailed($failed_items);

    $responseCode = Response::HTTP_OK;

    return $response;
  }

  #[\Override]
  public function studiosIdProjectsProjectIdDelete(string $id, string $project_id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return;
    }

    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    $result = $this->facade->getProcessor()->removeProject($user, $studio, $project_id);
    if ('not_found' === $result) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }
    if ('forbidden' === $result) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    $responseCode = Response::HTTP_NO_CONTENT;
  }

  #[\Override]
  public function studiosIdCommentsCommentIdDelete(string $id, string $comment_id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return;
    }

    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    $studioUser = $this->facade->getLoader()->loadStudioUser($user, $studio);
    if (!$studioUser instanceof StudioUser) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    $comment = $this->facade->getLoader()->loadStudioComment($comment_id);
    if (null === $comment || $comment->getStudio()?->getId() !== $studio->getId()) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    $isAdmin = $studioUser->isAdmin();
    $isOwner = $comment->getUser()?->getId() === $user->getId();
    if (!$isAdmin && !$isOwner) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    $this->facade->getProcessor()->deleteComment($user, $comment_id);
    $responseCode = Response::HTTP_NO_CONTENT;
  }

  #[\Override]
  public function studiosIdCommentsGet(string $id, string $accept_language, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $result = $this->loadStudioForListing($id, $cursor, $responseCode);
    if (null === $result) {
      return null;
    }

    $cursor_data = $this->decodeDateKeysetCursor($cursor);
    if (null === $cursor_data && null !== $cursor) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    $responseCode = Response::HTTP_OK;

    // Comments are only for logged-in users, and hidden from minors.
    $viewer = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$viewer instanceof User || $viewer->isMinor()) {
      return $this->facade->getResponseManager()->createCommentListResponse([], false);
    }

    $page = $this->facade->getLoader()->loadCommentsPage($result['studio'], $this->normalizeLimit($limit), $cursor_data);

    return $this->facade->getResponseManager()->createCommentListResponse(
      $page['comments'],
      $page['has_more'],
    );
  }

  #[\Override]
  public function studiosIdCommentsPost(string $id, StudioCommentCreateRequest $studio_comment_create_request, string $accept_language, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    if ($user->isMinor()) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    if (!$studio->isAllowComments()) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    $studioUser = $this->facade->getLoader()->loadStudioUser($user, $studio);
    if (!$studioUser instanceof StudioUser) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    // Sanitized before the checks, as redaction can make a text longer or leave it empty.
    $message = $this->facade->getProcessor()->sanitizeText(trim((string) $studio_comment_create_request->getMessage()), UserComment::MAX_TEXT_LENGTH) ?? '';
    if ('' === $message) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    if (AbstractRequestValidator::textLength($message) > UserComment::MAX_TEXT_LENGTH) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return ApiErrorResponse::createValidationModel([
        'message' => $this->facade->getRequestValidator()->__('api.comment.messageTooLong', ['%limit%' => UserComment::MAX_TEXT_LENGTH], $accept_language),
      ]);
    }

    // A reply goes under a visible top-level comment of this studio (replies are looked up by parent_id alone).
    $parent_id = $studio_comment_create_request->getParentId() ?? '';
    if ('' !== $parent_id) {
      $parent = $this->facade->getLoader()->loadStudioComment($parent_id);
      if (!$parent instanceof UserComment || $parent->getAutoHidden() || $parent->getIsDeleted()) {
        $responseCode = Response::HTTP_NOT_FOUND;

        return null;
      }

      if ($parent->getStudio()?->getId() !== $studio->getId() || null !== $parent->getParentId()) {
        $responseCode = Response::HTTP_BAD_REQUEST;

        return null;
      }
    }

    // Consume the token only once the request is valid, so rejected attempts do not use up the comment limit.
    if (null === $this->checkUserRateLimit($user, $this->studioCommentBurstLimiter)
      || null === $this->checkUserRateLimit($user, $this->studioCommentDailyLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $comment = $this->facade->getProcessor()->addComment($user, $studio, $message, $parent_id);
    if (null === $comment) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    $responseCode = Response::HTTP_CREATED;

    return $this->facade->getResponseManager()->createCommentResponse($comment);
  }

  #[\Override]
  public function studiosIdMembersUserIdPromotePost(string $id, string $user_id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $context = $this->loadMemberActionContext($id, $user_id, $responseCode);
    if (null === $context) {
      return;
    }

    $result = $this->facade->getProcessor()->promoteMember($context['logged_in_user'], $context['studio'], $context['target_user']);
    if (null === $result) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    $responseCode = Response::HTTP_NO_CONTENT;
  }

  #[\Override]
  public function studiosIdMembersUserIdDemotePost(string $id, string $user_id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $context = $this->loadMemberActionContext($id, $user_id, $responseCode);
    if (null === $context) {
      return;
    }

    $result = $this->facade->getProcessor()->demoteMember($context['logged_in_user'], $context['studio'], $context['target_user']);
    if (null === $result) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    $responseCode = Response::HTTP_NO_CONTENT;
  }

  #[\Override]
  public function studiosIdMembersUserIdBanPost(string $id, string $user_id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $context = $this->loadMemberActionContext($id, $user_id, $responseCode);
    if (null === $context) {
      return;
    }

    $result = $this->facade->getProcessor()->banMember($context['logged_in_user'], $context['studio'], $context['target_user']);
    if (null === $result) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    $responseCode = Response::HTTP_NO_CONTENT;
  }

  #[\Override]
  public function studiosIdBannedMembersGet(string $id, string $accept_language, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $context = $this->loadStudioAdminContext($id, $responseCode);
    if (null === $context) {
      return null;
    }
    $cursor_id = $this->decodeIdCursor($cursor);
    if (null !== $cursor && null === $cursor_id) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    $page = $this->facade->getLoader()->loadMembersPage($context['studio'], $this->normalizeLimit($limit), $cursor_id, StudioUser::STATUS_BANNED);
    $responseCode = Response::HTTP_OK;

    return $this->facade->getResponseManager()->createMemberListResponse($page['members'], $page['has_more'], $context['user'], false);
  }

  #[\Override]
  public function studiosIdMembersUserIdUnbanPost(string $id, string $user_id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $context = $this->loadStudioAdminContext($id, $responseCode);
    if (null === $context) {
      return;
    }

    $target = $this->facade->getLoader()->loadUserById($user_id);
    if (!$target instanceof User || !$this->facade->getProcessor()->unbanMember($context['user'], $context['studio'], $target)) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    $responseCode = Response::HTTP_NO_CONTENT;
  }

  #[\Override]
  public function studiosIdActivitiesGet(string $id, string $accept_language, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $logged_in_user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$logged_in_user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $studioUser = $this->facade->getLoader()->loadStudioUser($logged_in_user, $studio);
    if (!$studioUser instanceof StudioUser || !$studioUser->isAdmin()) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    $limit = $this->normalizeLimit($limit);
    $cursor_data = $this->decodeDateKeysetCursor($cursor);
    if (null === $cursor_data && null !== $cursor) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    $page = $this->facade->getLoader()->loadActivitiesPage($studio, $limit, $cursor_data);

    $responseCode = Response::HTTP_OK;

    return $this->facade->getResponseManager()->createActivityListResponse(
      $page['activities'],
      $page['has_more'],
    );
  }

  #[\Override]
  public function studiosIdUserProjectsGet(string $id, string $accept_language, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $responseCode = Response::HTTP_OK;

    return $this->facade->getResponseManager()->createUserProjectsResponse(
      $this->facade->getLoader()->loadUserProjectsWithStudioFlag($user, $studio),
    );
  }

  #[\Override]
  public function studiosIdJoinRequestsGet(string $id, string $accept_language, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $context = $this->loadAdminContext($id, $responseCode);
    if (null === $context) {
      return null;
    }

    $limit = $this->normalizeLimit($limit);
    $cursor_data = $this->decodeDateKeysetCursor($cursor);
    if (null === $cursor_data && null !== $cursor && '' !== $cursor) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    $page = $this->facade->getLoader()->loadPendingJoinRequestsPage($context['studio'], $limit, $cursor_data['date'] ?? null, $cursor_data['id'] ?? null);

    $responseCode = Response::HTTP_OK;

    return $this->facade->getResponseManager()->createJoinRequestListResponse(
      $page['join_requests'],
      $page['has_more'],
    );
  }

  #[\Override]
  public function studiosIdJoinRequestsRequestIdAcceptPost(string $id, string $request_id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $result = $this->loadAdminContextWithPendingJoinRequest($id, $request_id, $responseCode);
    if (null === $result) {
      return;
    }

    try {
      $this->facade->getProcessor()->acceptJoinRequest($result['user'], $result['studio'], $result['join_request']);
    } catch (UniqueConstraintViolationException) {
      // A parallel request added the membership first: the user is in, which is what accepting asks for.
    }

    $responseCode = Response::HTTP_OK;
  }

  #[\Override]
  public function studiosIdJoinRequestsRequestIdDeclinePost(string $id, string $request_id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $result = $this->loadAdminContextWithPendingJoinRequest($id, $request_id, $responseCode);
    if (null === $result) {
      return;
    }

    $this->facade->getProcessor()->declineJoinRequest($result['user'], $result['join_request']);
    $responseCode = Response::HTTP_OK;
  }

  #[\Override]
  public function studiosIdInvitesGet(string $id, string $accept_language, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $context = $this->loadAdminContext($id, $responseCode);
    if (null === $context) {
      return null;
    }

    $responseHeaders['Cache-Control'] = 'private, no-store';
    $responseCode = Response::HTTP_OK;

    return $this->facade->getResponseManager()->createInviteListResponse(
      $this->facade->getLoader()->loadStudioInvites($context['studio'])
    );
  }

  #[\Override]
  public function studiosIdInvitesPost(string $id, string $accept_language, ?StudioInviteCreateRequest $studio_invite_create_request, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $context = $this->loadAdminContext($id, $responseCode);
    if (null === $context) {
      return null;
    }

    $expires_at = $studio_invite_create_request?->getExpiresAt();
    if ($expires_at instanceof \DateTime && $expires_at <= new \DateTime()) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return null;
    }

    $invite = $this->facade->getProcessor()->createInvite(
      $context['user'],
      $context['studio'],
      $studio_invite_create_request?->getMaxUses(),
      $expires_at,
    );
    if (!$invite instanceof StudioInvite) {
      // Only reachable when the studio already has the maximum number of invites.
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return null;
    }

    $responseHeaders['Cache-Control'] = 'private, no-store';
    $responseCode = Response::HTTP_CREATED;

    return $this->facade->getResponseManager()->createInviteResponse($invite);
  }

  #[\Override]
  public function studiosIdInvitesInviteIdDelete(string $id, string $invite_id, string $accept_language, int &$responseCode, array &$responseHeaders): void
  {
    $context = $this->loadAdminContext($id, $responseCode);
    if (null === $context) {
      return;
    }

    $invite = $this->facade->getLoader()->loadStudioInviteById($invite_id);
    if (!$invite instanceof StudioInvite || $invite->getStudio()->getId() !== $context['studio']->getId()) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    $this->facade->getProcessor()->revokeInvite($invite);
    $responseCode = Response::HTTP_NO_CONTENT;
  }

  #[\Override]
  public function studiosJoinWithCodePost(StudioJoinWithCodeRequest $studio_join_with_code_request, string $accept_language, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    // Every attempt counts, successful or not: the limit is what keeps codes from being guessed.
    if (null === $this->checkUserRateLimit($user, $this->studioInviteRedeemBurstLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $invite = $this->facade->getLoader()->loadUsableStudioInvite($studio_join_with_code_request->getCode() ?? '');
    if (!$invite instanceof StudioInvite) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $responseCode = match ($this->facade->getProcessor()->joinStudioWithInvite($user, $invite)) {
      StudioManager::INVITE_JOINED => Response::HTTP_OK,
      StudioManager::INVITE_ALREADY_MEMBER => Response::HTTP_CONFLICT,
      StudioManager::INVITE_BANNED => Response::HTTP_FORBIDDEN,
      default => Response::HTTP_NOT_FOUND,
    };
    if (Response::HTTP_OK !== $responseCode && Response::HTTP_CONFLICT !== $responseCode) {
      return null;
    }

    $response = $this->facade->getResponseManager()->createStudioResponseWithUserContext($invite->getStudio(), $user);
    $this->facade->getResponseManager()->addStudioContentLocationToHeaders($responseHeaders, $invite->getStudio());

    return $response;
  }

  /**
   * @return array{user: User, studio: Studio, studio_user: StudioUser}|null
   */
  private function loadAdminContext(string $studio_id, int &$responseCode): ?array
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    $studio = $this->facade->getLoader()->loadVisibleStudio($studio_id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $studioUser = $this->facade->getLoader()->loadStudioUser($user, $studio);
    if (!$studioUser instanceof StudioUser || !$studioUser->isAdmin()) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    return ['user' => $user, 'studio' => $studio, 'studio_user' => $studioUser];
  }

  /**
   * @return array{user: User, studio: Studio, join_request: StudioJoinRequest}|null
   */
  private function loadAdminContextWithPendingJoinRequest(string $studio_id, string $request_id, int &$responseCode): ?array
  {
    $context = $this->loadAdminContext($studio_id, $responseCode);
    if (null === $context) {
      return null;
    }

    $joinRequest = $this->facade->getLoader()->loadJoinRequestById($request_id);
    if (null === $joinRequest || $joinRequest->getStudio()?->getId() !== $context['studio']->getId()) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    if ('pending' !== $joinRequest->getStatus()) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return null;
    }

    return ['user' => $context['user'], 'studio' => $context['studio'], 'join_request' => $joinRequest];
  }

  /**
   * @return array{studio: Studio, cursor_id: ?string}|null null if response was set (error)
   */
  private function loadStudioForListing(string $id, ?string $cursor, int &$responseCode): ?array
  {
    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    if (!$studio->isIsPublic()) {
      $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
      $studioUser = $this->facade->getLoader()->loadStudioUser($user, $studio);
      if (!$studioUser instanceof StudioUser) {
        $responseCode = Response::HTTP_FORBIDDEN;

        return null;
      }
    }

    $cursor_id = $this->decodeIdCursor($cursor);
    if (null === $cursor_id && null !== $cursor) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    return ['studio' => $studio, 'cursor_id' => $cursor_id];
  }

  private function normalizeLimit(int $limit): int
  {
    $limit = $limit > 0 ? $limit : self::DEFAULT_LIMIT;

    return min($limit, self::MAX_LIMIT);
  }

  /**
   * @return array{user: User, studio: Studio}|null
   */
  private function loadStudioAdminContext(string $id, int &$responseCode): ?array
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    $studio = $this->facade->getLoader()->loadVisibleStudio($id);
    if (!$studio instanceof Studio) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $membership = $this->facade->getLoader()->loadStudioUser($user, $studio);
    if (true !== $membership?->isAdmin()) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    return ['user' => $user, 'studio' => $studio];
  }

  /**
   * @return array{logged_in_user: User, studio: Studio, target_user: User, studio_user: StudioUser}|null
   */
  private function loadMemberActionContext(string $studio_id, string $user_id, int &$responseCode): ?array
  {
    // The caller is checked first: a non-admin must not learn who the members are.
    $context = $this->loadStudioAdminContext($studio_id, $responseCode);
    if (null === $context) {
      return null;
    }
    $studio = $context['studio'];

    $target_user = $this->facade->getLoader()->loadUserById($user_id);
    if (!$target_user instanceof User) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $studio_user = $this->facade->getLoader()->loadStudioUser($target_user, $studio);
    if (!$studio_user instanceof StudioUser) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    return ['logged_in_user' => $context['user'], 'studio' => $studio, 'target_user' => $target_user, 'studio_user' => $studio_user];
  }

  private function decodeIdCursor(?string $cursor): ?string
  {
    if (null === $cursor || '' === $cursor) {
      return null;
    }

    $decoded = base64_decode($cursor, true);
    if (false === $decoded || '' === $decoded) {
      return null;
    }

    return $decoded;
  }
}
