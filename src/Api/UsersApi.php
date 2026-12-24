<?php

declare(strict_types=1);

namespace App\Api;

use App\Api\Exceptions\ApiErrorResponse;
use App\Api\Services\Base\AbstractApiController;
use App\Api\Services\Search\SearchQuery;
use App\Api\Services\Studio\StudioApiLoader;
use App\Api\Services\Studio\StudioResponseManager;
use App\Api\Services\User\UserApiFacade;
use App\Api\Traits\CursorPaginationTrait;
use App\Api\Traits\KeysetCursorTrait;
use App\DB\Entity\Moderation\ContentReport;
use App\DB\Entity\Project\ProjectLike;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\Notifications\CatroNotification;
use App\DB\Entity\User\User;
use App\DB\Enum\ReportState;
use App\Security\Authentication\JwtRefresh\RefreshTokenService;
use App\Security\Authentication\PasswordSessionService;
use App\Security\Captcha\CaptchaVerifier;
use App\User\ResetPassword\PasswordResetRequestedEvent;
use Doctrine\ORM\EntityManagerInterface;
use OpenAPI\Server\Api\UsersApiInterface;
use OpenAPI\Server\Model\RegisterRequest;
use OpenAPI\Server\Model\ResetPasswordRequest;
use OpenAPI\Server\Model\StudioListResponse;
use OpenAPI\Server\Model\UpdateUserRequest;
use OpenAPI\Server\Model\UserDataExportResponse;
use OpenAPI\Server\Model\UserDataExportResponseCommentsInner;
use OpenAPI\Server\Model\UserDataExportResponseFollowersInner;
use OpenAPI\Server\Model\UserDataExportResponseNotificationsInner;
use OpenAPI\Server\Model\UserDataExportResponseProfile;
use OpenAPI\Server\Model\UserDataExportResponseProjectsInner;
use OpenAPI\Server\Model\UserDataExportResponseReactionsInner;
use OpenAPI\Server\Model\UserDataExportResponseReportsInner;
use OpenAPI\Server\Model\UserDataExportResponseStudiosInner;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface as RateLimiterFactory;

class UsersApi extends AbstractApiController implements UsersApiInterface
{
  use CursorPaginationTrait;
  use KeysetCursorTrait;
  use RateLimitTrait;

  private const int MAX_LIMIT = 50;

  public function __construct(
    private readonly UserApiFacade $facade,
    private readonly RateLimiterFactory $registrationAttemptBurstLimiter,
    private readonly RateLimiterFactory $registrationBurstLimiter,
    private readonly RateLimiterFactory $passwordResetBurstLimiter,
    private readonly RateLimiterFactory $dataExportDailyLimiter,
    private readonly RateLimiterFactory $accountChangeBurstLimiter,
    private readonly RateLimiterFactory $emailChangeDailyLimiter,
    private readonly RequestStack $request_stack,
    private readonly CaptchaVerifier $captchaVerifier,
    private readonly EntityManagerInterface $entity_manager,
    private readonly StudioApiLoader $studio_api_loader,
    private readonly StudioResponseManager $studio_response_manager,
    private readonly PasswordSessionService $password_sessions,
  ) {
  }

  #[\Override]
  public function usersMeDataExportGet(int &$responseCode, array &$responseHeaders): array|object|null
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();

    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    if (null === $this->checkUserRateLimit($user, $this->dataExportDailyLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $responseCode = Response::HTTP_OK;

    return $this->buildDataExportResponse($user);
  }

  /**
   * @throws \Exception
   */
  #[\Override]
  public function usersPost(RegisterRequest $register_request, string $accept_language, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $ip = $this->request_stack->getCurrentRequest()?->getClientIp() ?? 'unknown';
    // Validation says whether a username or email is taken: limit every attempt, dry runs included.
    if (null === $this->checkIpRateLimit($ip, $this->registrationAttemptBurstLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $register_request->setCurrentlyWorkingOn($this->facade->getProcessor()->sanitizeCurrentlyWorkingOn($register_request->getCurrentlyWorkingOn()));
    $validation_wrapper = $this->facade->getRequestValidator()->validateRegistration($register_request, $accept_language);

    if ($validation_wrapper->hasError()) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;
      $error_response = ApiErrorResponse::createValidationModel($validation_wrapper->getErrors());
      $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $error_response);
      $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

      return $error_response;
    }

    if (true === $register_request->isDryRun()) {
      $responseCode = Response::HTTP_NO_CONTENT;

      return null;
    }

    // Consume the token only once the input is valid, but before the captcha, so failed captchas stay limited.
    if (null === $this->checkIpRateLimit($ip, $this->registrationBurstLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $captchaResult = $this->captchaVerifier->verify($register_request->getCaptchaToken(), $ip);
    $responseHeaders['X-Captcha-Result'] = $captchaResult['result'];
    if (!$captchaResult['success']) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    $user = $this->facade->getProcessor()->registerUser($register_request, $this->facade->getRequestValidator()->isPictureScanPending());

    $responseCode = Response::HTTP_CREATED;
    $token = $this->facade->getAuthenticationManager()->createAuthenticationTokenFromUser($user);
    $refresh_token = $this->facade->getAuthenticationManager()->createRefreshTokenByUser($user);
    $response = $this->facade->getResponseManager()->createUserRegisteredResponse($token, $refresh_token);
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function usersMeDelete(int &$responseCode, array &$responseHeaders): void
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return;
    }

    $responseCode = Response::HTTP_NO_CONTENT;

    $this->facade->getProcessor()->deleteUser($user);
    $this->facade->getResponseManager()->addClearedAuthenticationCookiesToHeader($responseHeaders);
  }

  /**
   * @throws \Exception
   */
  #[\Override]
  public function usersMeGet(int &$responseCode, array &$responseHeaders): array|object|null
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    $responseCode = Response::HTTP_OK;
    $response = $this->facade->getResponseManager()->createExtendedUserDataResponse($user);
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function usersIdGet(string $id, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $user = $this->facade->getLoader()->findUserByID($id);

    if (!$user instanceof User) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $viewer = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$this->facade->getLoader()->canAccessProfile($user, $viewer)) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $responseCode = Response::HTTP_OK;
    $response = $this->facade->getResponseManager()->createUserProfileResponse($user, $viewer);
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function userIdStudiosGet(string $id, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $user = $this->facade->getLoader()->findUserByID($id);

    if (!$user instanceof User) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $viewer = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$this->facade->getLoader()->canAccessProfile($user, $viewer)) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $limit = min(max($limit, 1), self::MAX_LIMIT);
    $cursor_id = $this->decodeIdCursor($cursor);

    if (null === $cursor_id && null !== $cursor && '' !== $cursor) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    $is_own_profile = $viewer instanceof User && $viewer->getId() === $user->getId();
    $page = $this->studio_api_loader->loadUserStudiosPage($user, $limit, $cursor_id, $is_own_profile);

    $studio_responses = [];
    foreach ($page['studios'] as $studio) {
      $studio_responses[] = $this->studio_response_manager->createStudioResponseWithUserContext($studio, $viewer);
    }

    $next_cursor = null;
    if ($page['has_more'] && [] !== $page['studios']) {
      $last_studio = end($page['studios']);
      $su_id = $this->studio_api_loader->getStudioUserIdForCursor($user, $last_studio);
      if (null !== $su_id) {
        $next_cursor = base64_encode($su_id);
      }
    }

    $responseCode = Response::HTTP_OK;

    $response = new StudioListResponse();
    $response->setData($studio_responses);
    $response->setTotal($page['total']);
    $response->setHasMore($page['has_more']);
    $response->setNextCursor($next_cursor);

    return $response;
  }

  #[\Override]
  public function usersMePatch(UpdateUserRequest $update_user_request, string $accept_language, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;
      $this->clearPendingAuthenticationCookieRefresh();
      $this->facade->getResponseManager()->addClearedAuthenticationCookiesToHeader($responseHeaders);

      return null;
    }

    $new_email = $update_user_request->getEmail();
    $new_username = $update_user_request->getUsername();
    $email_change = null !== $new_email && $new_email !== $user->getEmail();
    $account_change = $email_change
      || null !== $update_user_request->getPassword()
      || (null !== $new_username && $new_username !== $user->getUsername());
    if ($account_change && null === $this->checkUserRateLimit($user, $this->accountChangeBurstLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $update_user_request->setCurrentlyWorkingOn($this->facade->getProcessor()->sanitizeCurrentlyWorkingOn($update_user_request->getCurrentlyWorkingOn()));
    $validation_wrapper = $this->facade->getRequestValidator()->validateUpdateRequest($user, $update_user_request, $accept_language);

    if ($validation_wrapper->hasError()) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;
      $error_response = ApiErrorResponse::createValidationModel($validation_wrapper->getErrors());
      $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $error_response);
      $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

      return $error_response;
    }

    $responseCode = Response::HTTP_NO_CONTENT;

    if (true === $update_user_request->isDryRun()) {
      return null;
    }

    // Every email change sends a verification mail.
    if ($email_change && null === $this->checkUserRateLimit($user, $this->emailChangeDailyLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $update = fn () => $this->facade->getProcessor()->updateUser($user, $update_user_request, $this->facade->getRequestValidator()->isPictureScanPending());
    // Same check the processor uses before it sets a new password.
    $password_change = null !== $update_user_request->getPassword() && '' !== $update_user_request->getPassword() && '0' !== $update_user_request->getPassword();
    if (!$password_change && null === $update_user_request->getUsername()) {
      $update();

      return null;
    }

    $tokens = $this->password_sessions->updateAccount($user, $this->request_stack->getCurrentRequest(), $password_change, $update);
    // The request listener may have refreshed the bearer before the change; don't let it overwrite these cookies.
    $this->clearPendingAuthenticationCookieRefresh();
    if (null === $tokens) {
      $this->facade->getResponseManager()->addClearedAuthenticationCookiesToHeader($responseHeaders);
    } else {
      $this->facade->getResponseManager()->addAuthenticationCookiesToHeader($tokens['bearer'], $tokens['refresh'], $responseHeaders);
    }

    return null;
  }

  private function clearPendingAuthenticationCookieRefresh(): void
  {
    $this->request_stack->getCurrentRequest()?->attributes->remove(RefreshTokenService::REFRESHED_BEARER_COOKIE_ATTRIBUTE);
    $this->request_stack->getCurrentRequest()?->attributes->remove(RefreshTokenService::CLEAR_AUTHENTICATION_COOKIES_ATTRIBUTE);
  }

  #[\Override]
  public function usersSearchGet(string $query, int $limit, ?string $cursor, string $attributes, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $words = SearchQuery::words($query);
    if (null === $words) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return SearchQuery::invalidQueryResponse();
    }

    // Elasticsearch only supports offset-based pagination (from/size), not keyset cursors
    $limit = min(max($limit, 1), self::MAX_LIMIT);
    $offset = $this->decodeCursorToOffset($cursor);

    $page = $this->facade->getLoader()->searchUsersPage(implode(' ', $words), $limit, $offset);
    $users = $page['items'];
    $has_more = $page['has_more'];

    $next_cursor = $has_more ? base64_encode((string) ($offset + $limit)) : null;

    $responseCode = Response::HTTP_OK;
    $response = $this->facade->getResponseManager()->createUsersListResponse($users, $has_more, $next_cursor, $attributes);
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function usersResetPasswordPost(ResetPasswordRequest $reset_password_request, string $accept_language, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $ip = $this->request_stack->getCurrentRequest()?->getClientIp() ?? 'unknown';
    if (null === $this->checkIpRateLimit($ip, $this->passwordResetBurstLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $validation_wrapper = $this->facade->getRequestValidator()->validateResetPasswordRequest($reset_password_request, $accept_language);

    if ($validation_wrapper->hasError()) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;
      $error_response = ApiErrorResponse::createValidationModel($validation_wrapper->getErrors());
      $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $error_response);
      $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

      return $error_response;
    }

    $captchaResult = $this->captchaVerifier->verify($reset_password_request->getCaptchaToken(), $ip);
    $responseHeaders['X-Captcha-Result'] = $captchaResult['result'];
    if (!$captchaResult['success']) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    // Do not reveal whether a user account was found or not.
    $email = $reset_password_request->getEmail();
    if (null !== $email && '' !== $email) {
      $this->facade->getEventDispatcher()->dispatch(new PasswordResetRequestedEvent($email));
    }
    $responseCode = Response::HTTP_NO_CONTENT;

    return null;
  }

  #[\Override]
  public function usersGet(?string $query, ?string $order_by, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $limit = min(max($limit, 1), self::MAX_LIMIT);

    if (null !== $order_by && '' !== $order_by) {
      if (null !== $query && '' !== trim($query)) {
        $responseCode = Response::HTTP_BAD_REQUEST;

        return null;
      }

      $recent = 'rank_recent' === $order_by;
      $offset = $this->decodeCursorToOffset($cursor);
      $users = $this->facade->getLoader()->getRankedUsers($recent, $limit + 1, $offset);

      $has_more = count($users) > $limit;
      if ($has_more) {
        array_pop($users);
      }

      $next_cursor = $has_more ? base64_encode((string) ($offset + $limit)) : null;
      $attributes = 'id,username,avatar,'.($recent ? 'ranking_score_recent' : 'ranking_score');

      $responseCode = Response::HTTP_OK;
      $response = $this->facade->getResponseManager()->createUsersListResponse($users, $has_more, $next_cursor, $attributes);
      $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
      $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

      return $response;
    }

    if (!$this->facade->getAuthenticationManager()->getAuthenticatedUser() instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    // With search query: Elasticsearch only supports offset-based pagination
    if (null !== $query && '' !== trim($query)) {
      $words = SearchQuery::words($query);
      if (null === $words) {
        $responseCode = Response::HTTP_BAD_REQUEST;

        return SearchQuery::invalidQueryResponse();
      }

      $offset = $this->decodeCursorToOffset($cursor);
      $page = $this->facade->getLoader()->searchUsersPage(implode(' ', $words), $limit, $offset);
      $users = $page['items'];
      $has_more = $page['has_more'];

      $next_cursor = $has_more ? base64_encode((string) ($offset + $limit)) : null;

      $responseCode = Response::HTTP_OK;
      $response = $this->facade->getResponseManager()->createUsersListResponse($users, $has_more, $next_cursor, 'ALL');
      $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
      $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

      return $response;
    }

    // No query: real keyset cursor pagination ordered by createdAt DESC
    $cursor_date = null;
    $cursor_id = null;
    if (null !== $cursor && '' !== $cursor) {
      $cursor_data = $this->decodeDateKeysetCursor($cursor);
      if (null === $cursor_data) {
        $responseCode = Response::HTTP_BAD_REQUEST;

        return null;
      }
      $cursor_date = $cursor_data['date'];
      $cursor_id = $cursor_data['id'];
    }

    $users = $this->facade->getLoader()->getAllUsersKeyset($limit + 1, $cursor_date, $cursor_id);

    $has_more = count($users) > $limit;
    if ($has_more) {
      array_pop($users);
    }

    $next_cursor = null;
    if ($has_more && [] !== $users) {
      $last = end($users);
      $created_at = $last->getCreatedAt();
      $last_id = $last->getId();
      if (null !== $created_at && null !== $last_id) {
        $next_cursor = $this->encodeDateKeysetCursor($created_at, $last_id);
      }
    }

    $responseCode = Response::HTTP_OK;
    $response = $this->facade->getResponseManager()->createUsersListResponse($users, $has_more, $next_cursor, 'ALL');
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  private function buildDataExportResponse(User $user): UserDataExportResponse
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
