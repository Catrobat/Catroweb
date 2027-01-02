<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\Services\AuthenticationManager;
use App\Api\Services\Studio\StudioApiFacade;
use App\Api\Services\Studio\StudioApiLoader;
use App\Api\Services\Studio\StudioApiProcessor;
use App\Api\Services\Studio\StudioRequestValidator;
use App\Api\Services\Studio\StudioResponseManager;
use App\Api\Services\ValidationWrapper;
use App\Api\StudiosApi;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use OpenAPI\Server\Model\ErrorResponse;
use OpenAPI\Server\Model\StudioAddProjectRequest;
use OpenAPI\Server\Model\StudioBatchAddProjectsRequest;
use OpenAPI\Server\Model\StudioBatchAddProjectsResponse;
use OpenAPI\Server\Model\StudioCommentCreateRequest;
use OpenAPI\Server\Model\StudioCommentListResponse;
use OpenAPI\Server\Model\StudioCommentResponse;
use OpenAPI\Server\Model\StudioJoinWithCodeRequest;
use OpenAPI\Server\Model\StudioListResponse;
use OpenAPI\Server\Model\StudioMemberListResponse;
use OpenAPI\Server\Model\StudioProjectListResponse;
use OpenAPI\Server\Model\StudioResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @internal
 */
#[CoversClass(StudiosApi::class)]
final class StudioApiTest extends TestCase
{
  private StudiosApi $api;
  private \PHPUnit\Framework\MockObject\Stub&StudioApiFacade $facade;
  private \PHPUnit\Framework\MockObject\Stub&StudioApiLoader $loader;
  private \PHPUnit\Framework\MockObject\Stub&StudioApiProcessor $processor;
  private \PHPUnit\Framework\MockObject\Stub&StudioResponseManager $response_manager;
  private \PHPUnit\Framework\MockObject\Stub&AuthenticationManager $auth_manager;

  #[\Override]
  protected function setUp(): void
  {
    $this->facade = $this->createStub(StudioApiFacade::class);
    $this->loader = $this->createStub(StudioApiLoader::class);
    $this->processor = $this->createStub(StudioApiProcessor::class);
    $this->response_manager = $this->createStub(StudioResponseManager::class);
    $this->auth_manager = $this->createStub(AuthenticationManager::class);

    $this->facade->method('getLoader')->willReturn($this->loader);
    $this->facade->method('getProcessor')->willReturn($this->processor);
    $this->facade->method('getResponseManager')->willReturn($this->response_manager);
    $this->facade->method('getAuthenticationManager')->willReturn($this->auth_manager);

    $this->api = $this->createApi();
  }

  private function createApi(?RateLimiterFactory $invite_redeem = null, ?RateLimiterFactory $project_add = null, ?RateLimiterFactory $create_daily = null, ?RateLimiterFactory $comment_burst = null): StudiosApi
  {
    $no_limit = new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage());

    return new StudiosApi($this->facade, $create_daily ?? $no_limit, $comment_burst ?? $no_limit, $invite_redeem ?? $no_limit, $no_limit, $no_limit, $project_add ?? $no_limit);
  }

  private function createApiWithLoader(StudioApiLoader $loader): StudiosApi
  {
    $facade = $this->createStub(StudioApiFacade::class);
    $facade->method('getLoader')->willReturn($loader);
    $facade->method('getProcessor')->willReturn($this->processor);
    $facade->method('getResponseManager')->willReturn($this->response_manager);
    $facade->method('getAuthenticationManager')->willReturn($this->auth_manager);
    $no_limit = new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage());

    return new StudiosApi($facade, $no_limit, $no_limit, $no_limit, $no_limit, $no_limit, $no_limit);
  }

  #[Group('unit')]
  public function testJoinWithCodeIsRateLimitedPerUser(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $api = $this->createApi(invite_redeem: new RateLimiterFactory(['id' => 'redeem', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '15 minutes'], new InMemoryStorage()));
    $request = new StudioJoinWithCodeRequest(['code' => 'NOSUCHCODE']);
    $response_headers = [];

    $response_code = 200;
    $api->studiosJoinWithCodePost($request, 'en', $response_code, $response_headers);
    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);

    $response_code = 200;
    $api->studiosJoinWithCodePost($request, 'en', $response_code, $response_headers);
    $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response_code);
  }

  #[Group('unit')]
  public function testStudioGetReturnsListResponse(): void
  {
    $response_code = 200;
    $response_headers = [];
    $expected = new StudioListResponse();
    $expected->setData([]);
    $expected->setHasMore(false);

    $this->loader->method('loadStudiosPage')->willReturn(['studios' => [], 'has_more' => false]);
    $this->response_manager->method('createStudioListResponse')->willReturn($expected);

    $result = $this->api->studiosGet('en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(StudioListResponse::class, $result);
  }

  #[Group('unit')]
  public function testStudioGetBadCursorReturns400(): void
  {
    $response_code = 200;
    $response_headers = [];

    $result = $this->api->studiosGet('en', 20, 'invalid!!!', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testStudioIdGetNotFoundReturns404(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->loader->method('loadVisibleStudio')->willReturn(null);

    $result = $this->api->studiosIdGet('nonexistent', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testStudioIdGetPrivateNonMemberReturnsOk(): void
  {
    $response_code = 200;
    $response_headers = [];

    $studio = $this->createStub(Studio::class);
    $studio->method('isIsPublic')->willReturn(false);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);
    $this->auth_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->loader->method('loadStudioUser')->willReturn(null);

    $result = $this->api->studiosIdGet('some-id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertNotNull($result);
  }

  #[Group('unit')]
  public function testStudioIdMembersGetNotFoundReturns404(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->loader->method('loadVisibleStudio')->willReturn(null);

    $result = $this->api->studiosIdMembersGet('nonexistent', 'en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testStudioIdMembersGetReturnsListResponse(): void
  {
    $response_code = 200;
    $response_headers = [];

    $studio = $this->createStub(Studio::class);
    $studio->method('isIsPublic')->willReturn(true);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);
    $this->loader->method('loadMembersPage')->willReturn(['members' => [], 'has_more' => false]);
    $this->response_manager->method('createMemberListResponse')
      ->willReturn(new StudioMemberListResponse())
    ;

    $result = $this->api->studiosIdMembersGet('some-id', 'en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(StudioMemberListResponse::class, $result);
  }

  #[Group('unit')]
  public function testJoinStudioUnauthenticatedReturns401(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->auth_manager->method('getAuthenticatedUser')->willReturn(null);

    $this->api->studiosIdJoinPost('some-id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
  }

  #[Group('unit')]
  public function testStudiosPostTrimsNameBeforeAndAfterSanitize(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);

    $this->processor->method('sanitizeText')->willReturnCallback(
      static fn (?string $text): ?string => 'Panda Gang' === $text ? ' Panda Gang ' : $text,
    );
    $validator = $this->createStub(StudioRequestValidator::class);
    $validator->method('validateCreate')->willReturn(new ValidationWrapper());
    $this->facade->method('getRequestValidator')->willReturn($validator);
    $this->processor->method('create')->willReturnCallback(static function (User $creator, string $name): Studio {
      self::assertSame('Panda Gang', $name);

      return new Studio();
    });
    $this->response_manager->method('createStudioResponse')->willReturn(new StudioResponse());

    $response_code = 200;
    $response_headers = [];
    $this->api->studiosPost('en', '  Panda Gang  ', 'Description', true, true, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CREATED, $response_code);
  }

  #[Group('unit')]
  public function testJoinStudioAlreadyMemberReturnsConflict(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);

    $studio = $this->createStub(Studio::class);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);

    $studioUser = $this->createStub(StudioUser::class);
    $studioUser->method('isActive')->willReturn(true);
    $this->loader->method('loadStudioUserAnyStatus')->willReturn($studioUser);

    $this->api->studiosIdJoinPost('some-id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CONFLICT, $response_code);
  }

  #[Group('unit')]
  public function testJoinStudioLosingARaceReturnsConflict(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->auth_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $this->loader->method('loadVisibleStudio')->willReturn($this->createStub(Studio::class));
    $this->loader->method('loadStudioUserAnyStatus')->willReturn(null);
    $this->processor->method('joinStudio')->willThrowException($this->createStub(UniqueConstraintViolationException::class));

    $this->api->studiosIdJoinPost('some-id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CONFLICT, $response_code);
  }

  #[Group('unit')]
  public function testJoinStudioExistingPendingOrDeclinedRequestReturnsConflict(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->auth_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $this->loader->method('loadVisibleStudio')->willReturn($this->createStub(Studio::class));
    $this->loader->method('loadStudioUserAnyStatus')->willReturn(null);
    $this->processor->method('joinStudio')->willReturn(StudioApiProcessor::JOIN_CONFLICT);

    $this->api->studiosIdJoinPost('some-id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CONFLICT, $response_code);
  }

  #[Group('unit')]
  public function testJoinStudioWithoutAdminReturnsUnprocessable(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->auth_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $this->loader->method('loadVisibleStudio')->willReturn($this->createStub(Studio::class));
    $this->loader->method('loadStudioUserAnyStatus')->willReturn(null);
    $this->processor->method('joinStudio')->willReturn(StudioApiProcessor::JOIN_NO_ADMIN);

    $this->api->studiosIdJoinPost('some-id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
  }

  #[Group('unit')]
  public function testJoinStudioOkReturns200(): void
  {
    $response_code = 500;
    $response_headers = [];

    $this->auth_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $this->loader->method('loadVisibleStudio')->willReturn($this->createStub(Studio::class));
    $this->loader->method('loadStudioUserAnyStatus')->willReturn(null);
    $this->processor->method('joinStudio')->willReturn(StudioApiProcessor::JOIN_OK);

    $this->api->studiosIdJoinPost('some-id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  #[Group('unit')]
  public function testAcceptJoinRequestLosingARaceReturnsOk(): void
  {
    $response_code = 200;
    $response_headers = [];

    $studio = $this->createStub(Studio::class);
    $studio->method('getId')->willReturn('studio-1');
    $join_request = $this->createStub(StudioJoinRequest::class);
    $join_request->method('getStudio')->willReturn($studio);
    $join_request->method('getStatus')->willReturn('pending');
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $this->loader->method('loadVisibleStudio')->willReturn($studio);
    $this->loader->method('loadStudioUser')->willReturn((new StudioUser())->setRole(StudioUser::ROLE_ADMIN)->setStatus(StudioUser::STATUS_ACTIVE));
    $this->loader->method('loadJoinRequestById')->willReturn($join_request);
    $this->processor->method('acceptJoinRequest')->willThrowException($this->createStub(UniqueConstraintViolationException::class));

    $this->api->studiosIdJoinRequestsRequestIdAcceptPost('studio-1', 'request-1', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  #[Group('unit')]
  public function testJoinStudioBannedReturnsForbidden(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);

    $studio = $this->createStub(Studio::class);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);

    $studioUser = $this->createStub(StudioUser::class);
    $studioUser->method('isActive')->willReturn(false);
    $this->loader->method('loadStudioUserAnyStatus')->willReturn($studioUser);

    $this->api->studiosIdJoinPost('some-id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
  }

  #[Group('unit')]
  public function testLeaveStudioAdminReturnsUnprocessable(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);

    $studio = $this->createStub(Studio::class);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);

    $studioUser = $this->createStub(StudioUser::class);
    $studioUser->method('isAdmin')->willReturn(true);
    $this->loader->method('loadStudioUser')->willReturn($studioUser);

    $this->api->studiosIdLeaveDelete('some-id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
  }

  #[Group('unit')]
  public function testStudioProjectsGetReturnsListResponse(): void
  {
    $response_code = 200;
    $response_headers = [];

    $studio = $this->createStub(Studio::class);
    $studio->method('isIsPublic')->willReturn(true);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);
    $this->loader->method('loadProjectsPage')->willReturn(['projects' => [], 'has_more' => false]);
    $this->response_manager->method('createProjectListResponse')
      ->willReturn(new StudioProjectListResponse())
    ;

    $result = $this->api->studiosIdProjectsGet('some-id', 'en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(StudioProjectListResponse::class, $result);
  }

  #[Group('unit')]
  public function testStudioProjectsGetPassesDecodedKeysetCursor(): void
  {
    $expected_date = new \DateTimeImmutable('2026-01-02T03:04:05.000000+00:00');
    $cursor = base64_encode('2026-01-02T03:04:05.000000+00:00|42');
    $studio = $this->createStub(Studio::class);
    $studio->method('isIsPublic')->willReturn(true);

    $loader = $this->createMock(StudioApiLoader::class);
    $loader->method('loadVisibleStudio')->willReturn($studio);
    $loader->expects($this->once())
      ->method('loadProjectsPage')
      ->with($studio, 20, $this->equalTo(['date' => $expected_date, 'id' => '42']), null)
      ->willReturn(['projects' => [], 'has_more' => false])
    ;
    $this->response_manager->method('createProjectListResponse')
      ->willReturn(new StudioProjectListResponse())
    ;

    $response_code = 200;
    $response_headers = [];
    $result = $this->createApiWithLoader($loader)->studiosIdProjectsGet('some-id', 'en', 20, $cursor, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(StudioProjectListResponse::class, $result);
  }

  #[Group('unit')]
  public function testStudioProjectsGetTreatsEmptyCursorAsFirstPage(): void
  {
    $studio = $this->createStub(Studio::class);
    $studio->method('isIsPublic')->willReturn(true);

    $loader = $this->createMock(StudioApiLoader::class);
    $loader->method('loadVisibleStudio')->willReturn($studio);
    $loader->expects($this->once())
      ->method('loadProjectsPage')
      ->with($studio, 20, null, null)
      ->willReturn(['projects' => [], 'has_more' => false])
    ;
    $this->response_manager->method('createProjectListResponse')
      ->willReturn(new StudioProjectListResponse())
    ;

    $response_code = 200;
    $response_headers = [];
    $result = $this->createApiWithLoader($loader)->studiosIdProjectsGet('some-id', 'en', 20, '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(StudioProjectListResponse::class, $result);
  }

  #[Group('unit')]
  #[DataProvider('invalidProjectCursors')]
  public function testStudioProjectsGetBadCursorReturns400(string $cursor): void
  {
    $response_code = 200;
    $response_headers = [];
    $studio = $this->createStub(Studio::class);
    $studio->method('isIsPublic')->willReturn(true);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);

    $result = $this->api->studiosIdProjectsGet('some-id', 'en', 20, $cursor, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertNull($result);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function invalidProjectCursors(): iterable
  {
    yield 'malformed base64' => ['invalid!!!'];
    yield 'legacy bare id' => [base64_encode('42')];
    yield 'non-numeric id' => [base64_encode('2026-01-02T03:04:05.000000+00:00|not-an-int')];
    yield 'zero id' => [base64_encode('2026-01-02T03:04:05.000000+00:00|0')];
    yield 'negative id' => [base64_encode('2026-01-02T03:04:05.000000+00:00|-1')];
    yield 'overflow id' => [base64_encode('2026-01-02T03:04:05.000000+00:00|999999999999999999999999')];
    yield 'null byte in date' => [base64_encode("2026-02-28T03:04:05.000000+00:00\0|42")];
    yield 'impossible date' => [base64_encode('2026-02-30T03:04:05.000000+00:00|42')];
    yield 'impossible date without microseconds' => [base64_encode('2026-02-30T03:04:05+00:00|42')];
  }

  #[Group('unit')]
  public function testAddProjectNotMemberReturnsForbidden(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);

    $studio = $this->createStub(Studio::class);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);
    $this->loader->method('loadStudioUser')->willReturn(null);

    $request = $this->createStub(StudioAddProjectRequest::class);
    $request->method('getProjectId')->willReturn('project-1');

    $this->api->studiosIdProjectsPost('some-id', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
  }

  #[Group('unit')]
  public function testStudioCommentsGetReturnsListResponse(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->auth_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $studio = $this->createStub(Studio::class);
    $studio->method('isIsPublic')->willReturn(true);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);
    $this->loader->method('loadCommentsPage')->willReturn(['comments' => [], 'has_more' => false]);
    $this->response_manager->method('createCommentListResponse')
      ->willReturn(new StudioCommentListResponse())
    ;

    $result = $this->api->studiosIdCommentsGet('some-id', 'en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(StudioCommentListResponse::class, $result);
  }

  #[Group('unit')]
  public function testCreateValidatesTheSanitizedNameAndDescription(): void
  {
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $this->processor->method('sanitizeText')->willReturnCallback(static fn (?string $text, int $max_length): ?string => null === $text ? null : 'sanitized '.$text);

    $request_validator = $this->createMock(StudioRequestValidator::class);
    $request_validator->expects($this->once())
      ->method('validateCreate')
      ->with('sanitized Name', 'sanitized Description', null, 'en')
      ->willReturn((new ValidationWrapper())->addError('too long', 'name'))
    ;
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $response_code = 200;
    $response_headers = [];
    $this->api->studiosPost('en', 'Name', 'Description', true, true, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
  }

  #[Group('unit')]
  public function testCreateOnlyCountsValidAttemptsTowardsTheDailyLimit(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->processor->method('sanitizeText')->willReturnArgument(0);
    $this->processor->method('create')->willReturn($this->createStub(Studio::class));

    $invalid = (new ValidationWrapper())->addError('too long', 'name');
    $request_validator = $this->createStub(StudioRequestValidator::class);
    $request_validator->method('validateCreate')->willReturnOnConsecutiveCalls($invalid, $invalid, new ValidationWrapper(), new ValidationWrapper());
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $api = $this->createApi(create_daily: new RateLimiterFactory(['id' => 'create', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 day'], new InMemoryStorage()));
    $response_headers = [];

    for ($attempt = 0; $attempt < 2; ++$attempt) {
      $response_code = 200;
      $api->studiosPost('en', 'Name', 'Description', true, true, null, $response_code, $response_headers);
      $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    }

    $response_code = 200;
    $api->studiosPost('en', 'Name', 'Description', true, true, null, $response_code, $response_headers);
    $this->assertSame(Response::HTTP_CREATED, $response_code);

    $response_code = 200;
    $api->studiosPost('en', 'Name', 'Description', true, true, null, $response_code, $response_headers);
    $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response_code);
  }

  #[Group('unit')]
  public function testUpdateValidatesTheSanitizedNameAndDescription(): void
  {
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $studio = $this->createStub(Studio::class);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);
    $studio_user = $this->createStub(StudioUser::class);
    $studio_user->method('isAdmin')->willReturn(true);
    $this->loader->method('loadStudioUser')->willReturn($studio_user);
    $this->processor->method('sanitizeText')->willReturnCallback(static fn (?string $text, int $max_length): ?string => null === $text ? null : 'sanitized '.$text);

    $request_validator = $this->createMock(StudioRequestValidator::class);
    $request_validator->expects($this->once())
      ->method('validateUpdate')
      ->with($studio, 'sanitized Name', null, null, 'en')
      ->willReturn((new ValidationWrapper())->addError('too long', 'name'))
    ;
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $response_code = 200;
    $response_headers = [];
    $this->api->studiosIdPatch('some-id', 'en', 'Name', null, null, null, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
  }

  #[Group('unit')]
  public function testPostCommentEmptyMessageReturns400(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);

    $studio = $this->createStub(Studio::class);
    $studio->method('isAllowComments')->willReturn(true);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);

    $studioUser = $this->createStub(StudioUser::class);
    $this->loader->method('loadStudioUser')->willReturn($studioUser);

    $request = $this->createStub(StudioCommentCreateRequest::class);
    $request->method('getMessage')->willReturn('   ');

    $result = $this->api->studiosIdCommentsPost('some-id', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testPostCommentSuccessReturnsCreated(): void
  {
    $this->processor->method('sanitizeText')->willReturnArgument(0);
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);

    $studio = $this->createStub(Studio::class);
    $studio->method('isAllowComments')->willReturn(true);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);

    $studioUser = $this->createStub(StudioUser::class);
    $this->loader->method('loadStudioUser')->willReturn($studioUser);

    $comment = $this->createStub(UserComment::class);
    $this->processor->method('addComment')->willReturn($comment);

    $commentResponse = new StudioCommentResponse();
    $this->response_manager->method('createCommentResponse')->willReturn($commentResponse);

    $request = $this->createStub(StudioCommentCreateRequest::class);
    $request->method('getMessage')->willReturn('Hello studio!');

    $result = $this->api->studiosIdCommentsPost('some-id', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CREATED, $response_code);
    $this->assertInstanceOf(StudioCommentResponse::class, $result);
  }

  #[Group('unit')]
  public function testPostCommentTooLongReturnsUnprocessableEntity(): void
  {
    $this->processor->method('sanitizeText')->willReturnArgument(0);
    $this->auth_manager->method('getAuthenticatedUser')->willReturn(new User());
    $this->loader->method('loadVisibleStudio')->willReturn(new Studio()->setId('studio-1')->setAllowComments(true));
    $this->loader->method('loadStudioUser')->willReturn(new StudioUser());
    $request_validator = $this->createStub(StudioRequestValidator::class);
    $request_validator->method('__')->willReturnArgument(0);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);
    $request = new StudioCommentCreateRequest(['message' => str_repeat('a', UserComment::MAX_TEXT_LENGTH + 1)]);
    $code = 200;
    $headers = [];

    $result = $this->api->studiosIdCommentsPost('studio-1', $request, 'en', $code, $headers);

    self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $code);
    self::assertInstanceOf(ErrorResponse::class, $result);
    $detail = $result->getError()?->getDetails()[0] ?? null;
    self::assertSame('api.comment.messageTooLong', $detail?->getMessage());
  }

  #[Group('unit')]
  public function testPostCommentDoesNotConsumeRateLimitWhenInputIsInvalid(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->loader->method('loadVisibleStudio')->willReturn(new Studio()->setId('studio-1')->setAllowComments(true));
    $this->loader->method('loadStudioUser')->willReturn(new StudioUser());
    $this->processor->method('sanitizeText')->willReturnCallback(static fn (?string $text): ?string => $text);
    $this->processor->method('addComment')->willReturn(new UserComment());
    $this->response_manager->method('createCommentResponse')->willReturn(new StudioCommentResponse());

    $api = $this->createApi(
      comment_burst: new RateLimiterFactory(['id' => 'comment-burst', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new InMemoryStorage()),
    );

    $headers = [];
    $code = 200;
    $api->studiosIdCommentsPost('studio-1', new StudioCommentCreateRequest(['message' => '   ']), 'en', $code, $headers);
    self::assertSame(Response::HTTP_BAD_REQUEST, $code);

    $code = 200;
    $api->studiosIdCommentsPost('studio-1', new StudioCommentCreateRequest(['message' => 'Valid comment']), 'en', $code, $headers);
    self::assertSame(Response::HTTP_CREATED, $code);
  }

  #[Group('unit')]
  #[DataProvider('invalidParents')]
  public function testPostCommentRejectsInvalidParent(?UserComment $parent, int $expected_code): void
  {
    $this->processor->method('sanitizeText')->willReturnArgument(0);
    $this->auth_manager->method('getAuthenticatedUser')->willReturn(new User());
    $this->loader->method('loadVisibleStudio')->willReturn(new Studio()->setId('studio-1')->setAllowComments(true));
    $this->loader->method('loadStudioUser')->willReturn(new StudioUser());
    $this->loader->method('loadStudioComment')->willReturn($parent);
    $request = new StudioCommentCreateRequest(['message' => 'Hello', 'parent_id' => 'parent']);
    $code = 200;
    $headers = [];

    $result = $this->api->studiosIdCommentsPost('studio-1', $request, 'en', $code, $headers);

    self::assertSame($expected_code, $code);
    self::assertNull($result);
  }

  /**
   * @return iterable<string, array{UserComment|null, int}>
   */
  public static function invalidParents(): iterable
  {
    $studio = new Studio()->setId('studio-1');
    $other_studio = new Studio()->setId('studio-2');

    yield 'missing' => [null, Response::HTTP_NOT_FOUND];
    yield 'hidden' => [new UserComment()->setStudio($studio)->setAutoHidden(true), Response::HTTP_NOT_FOUND];
    yield 'deleted' => [new UserComment()->setStudio($studio)->setIsDeleted(true), Response::HTTP_NOT_FOUND];
    yield 'other studio' => [new UserComment()->setStudio($other_studio), Response::HTTP_BAD_REQUEST];
    yield 'project comment' => [new UserComment(), Response::HTTP_BAD_REQUEST];
    yield 'reply' => [new UserComment()->setStudio($studio)->setParentId('top'), Response::HTTP_BAD_REQUEST];
  }

  #[Group('unit')]
  public function testBatchAddCostsOneProjectAddTokenPerProject(): void
  {
    $user = new User();
    $user->setId('user-1');
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->loader->method('loadVisibleStudio')->willReturn(new Studio());
    $this->loader->method('loadStudioUser')->willReturn(new StudioUser());
    $this->processor->method('checkProjects')->willReturn(['addable' => ['p1', 'p2'], 'failed' => []]);
    $this->processor->method('addProjects')->willReturn(['added' => [], 'failed' => []]);
    $api = $this->createApi(project_add: new RateLimiterFactory(['id' => 'add', 'policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 hour'], new InMemoryStorage()));
    $request = new StudioBatchAddProjectsRequest(['project_ids' => ['p1', 'p2']]);
    $code = 200;
    $headers = [];

    $api->studiosIdBatchAddProjectsPost('studio', $request, 'en', $code, $headers);
    self::assertSame(Response::HTTP_OK, $code);

    $api->studiosIdBatchAddProjectsPost('studio', $request, 'en', $code, $headers);
    self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $code);
  }

  /**
   * The projects are checked again while adding, so only those paid for may be passed on.
   */
  #[Group('unit')]
  public function testBatchAddChargesAndAddsOnlyProjectsThatPassedTheCheck(): void
  {
    $user = new User();
    $user->setId('user-1');
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->loader->method('loadVisibleStudio')->willReturn(new Studio());
    $this->loader->method('loadStudioUser')->willReturn(new StudioUser());
    $refused = ['project_id' => 'p1', 'reason' => 'conflict'];
    $this->processor->method('checkProjects')->willReturnOnConsecutiveCalls(
      ['addable' => [], 'failed' => [$refused, $refused]],
      ['addable' => ['p2'], 'failed' => [$refused]],
      ['addable' => ['p2'], 'failed' => [$refused]],
    );
    $this->processor->method('addProjects')->willReturnCallback(
      static fn (User $user, Studio $studio, array $project_ids): array => ['added' => $project_ids, 'failed' => []]
    );
    $api = $this->createApi(project_add: new RateLimiterFactory(['id' => 'add', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage()));
    $request = new StudioBatchAddProjectsRequest(['project_ids' => ['p1', 'p2']]);
    $headers = [];

    foreach ([[], ['p2']] as $expected_added) {
      $code = 200;
      $response = $api->studiosIdBatchAddProjectsPost('studio', $request, 'en', $code, $headers);
      self::assertSame(Response::HTTP_OK, $code);
      self::assertInstanceOf(StudioBatchAddProjectsResponse::class, $response);
      self::assertSame($expected_added, $response->getAdded());
      self::assertCount(2 - \count($expected_added), $response->getFailed() ?? []);
    }

    $api->studiosIdBatchAddProjectsPost('studio', $request, 'en', $code, $headers);
    self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $code);
  }

  #[Group('unit')]
  public function testAddProjectChargesAndAddsOnlyAProjectThatPassedTheCheck(): void
  {
    $user = new User();
    $user->setId('user-1');
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->loader->method('loadVisibleStudio')->willReturn(new Studio());
    $this->loader->method('loadStudioUser')->willReturn(new StudioUser());
    $this->processor->method('checkProjects')->willReturnOnConsecutiveCalls(
      ['addable' => [], 'failed' => [['project_id' => 'p1', 'reason' => 'not_found']]],
      ['addable' => [], 'failed' => [['project_id' => 'p1', 'reason' => 'conflict']]],
      ['addable' => ['p1'], 'failed' => []],
      ['addable' => ['p1'], 'failed' => []],
    );
    // Would accept every project, like one that became addable right after the check.
    $this->processor->method('addProject')->willReturn('ok');
    $api = $this->createApi(project_add: new RateLimiterFactory(['id' => 'add', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage()));
    $request = new StudioAddProjectRequest(['project_id' => 'p1']);
    $headers = [];

    foreach ([Response::HTTP_NOT_FOUND, Response::HTTP_CONFLICT, Response::HTTP_CREATED, Response::HTTP_TOO_MANY_REQUESTS] as $expected_code) {
      $code = 200;
      $api->studiosIdProjectsPost('studio', $request, 'en', $code, $headers);
      self::assertSame($expected_code, $code);
    }
  }

  #[Group('unit')]
  public function testPostCommentDisabledReturnsForbidden(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);

    $studio = $this->createStub(Studio::class);
    $studio->method('isAllowComments')->willReturn(false);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);

    $request = $this->createStub(StudioCommentCreateRequest::class);

    $result = $this->api->studiosIdCommentsPost('some-id', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testDeleteProjectForbiddenByProcessorReturnsForbidden(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);

    $studio = $this->createStub(Studio::class);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);
    // Membership is decided by the processor: the project's owner may remove it without being a member.
    $this->processor->method('removeProject')->willReturn('forbidden');

    $this->api->studiosIdProjectsProjectIdDelete('some-id', 'project-1', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
  }

  #[Group('unit')]
  public function testUnbanRequiresAuthentication(): void
  {
    $code = 200;
    $headers = [];
    $this->api->studiosIdMembersUserIdUnbanPost('studio', 'target', 'en', $code, $headers);
    self::assertSame(Response::HTTP_UNAUTHORIZED, $code);
  }

  #[Group('unit')]
  public function testBannedAdminCannotUnbanOrListBans(): void
  {
    $this->auth_manager->method('getAuthenticatedUser')->willReturn(new User());
    $this->loader->method('loadVisibleStudio')->willReturn(new Studio());
    // The loader returns only active memberships, even for someone whose old role was admin.
    $this->loader->method('loadStudioUser')->willReturn(null);
    $code = 200;
    $headers = [];
    $this->api->studiosIdMembersUserIdUnbanPost('studio', 'target', 'en', $code, $headers);
    self::assertSame(Response::HTTP_FORBIDDEN, $code);
    $result = $this->api->studiosIdBannedMembersGet('studio', 'en', 20, null, $code, $headers);
    self::assertSame(Response::HTTP_FORBIDDEN, $code);
    self::assertNull($result);
  }

  #[Group('unit')]
  public function testAdminCanUnban(): void
  {
    $admin = new User();
    $studio = new Studio();
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($admin);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);
    $this->loader->method('loadStudioUser')->willReturn((new StudioUser())->setRole(StudioUser::ROLE_ADMIN)->setStatus(StudioUser::STATUS_ACTIVE));
    $this->loader->method('loadUserById')->willReturn(new User());
    $this->processor->method('unbanMember')->willReturn(true);
    $code = 200;
    $headers = [];
    $this->api->studiosIdMembersUserIdUnbanPost('studio', 'target', 'en', $code, $headers);
    self::assertSame(Response::HTTP_NO_CONTENT, $code);
  }

  #[Group('unit')]
  public function testAdminUnbanWithoutExistingBanReturnsNotFound(): void
  {
    $this->auth_manager->method('getAuthenticatedUser')->willReturn(new User());
    $this->loader->method('loadVisibleStudio')->willReturn(new Studio());
    $this->loader->method('loadStudioUser')->willReturn((new StudioUser())->setRole(StudioUser::ROLE_ADMIN)->setStatus(StudioUser::STATUS_ACTIVE));
    $this->loader->method('loadUserById')->willReturn(new User());
    $this->processor->method('unbanMember')->willReturn(false);
    $code = 200;
    $headers = [];
    $this->api->studiosIdMembersUserIdUnbanPost('studio', 'target', 'en', $code, $headers);
    self::assertSame(Response::HTTP_NOT_FOUND, $code);
  }

  #[Group('unit')]
  public function testInviteListIsPrivateAndNotCached(): void
  {
    $this->auth_manager->method('getAuthenticatedUser')->willReturn(new User());
    $this->loader->method('loadVisibleStudio')->willReturn(new Studio());
    $this->loader->method('loadStudioUser')->willReturn((new StudioUser())->setRole(StudioUser::ROLE_ADMIN)->setStatus(StudioUser::STATUS_ACTIVE));
    $this->loader->method('loadStudioInvites')->willReturn([]);
    $this->response_manager->method('createInviteListResponse')->willReturn(new \OpenAPI\Server\Model\StudioInviteListResponse(['data' => []]));
    $code = 200;
    $headers = [];
    $this->api->studiosIdInvitesGet('studio', 'en', $code, $headers);
    self::assertSame(Response::HTTP_OK, $code);
    self::assertSame('private, no-store', $headers['Cache-Control']);
  }

  #[Group('unit')]
  public function testCreatedInviteIsPrivateAndNotCached(): void
  {
    $studio = new Studio();
    $this->auth_manager->method('getAuthenticatedUser')->willReturn(new User());
    $this->loader->method('loadVisibleStudio')->willReturn($studio);
    $this->loader->method('loadStudioUser')->willReturn((new StudioUser())->setRole(StudioUser::ROLE_ADMIN)->setStatus(StudioUser::STATUS_ACTIVE));
    $this->processor->method('createInvite')->willReturn(new \App\DB\Entity\Studio\StudioInvite($studio, 'CLASS1CODE', null, null, null));
    $this->response_manager->method('createInviteResponse')->willReturn(new \OpenAPI\Server\Model\StudioInviteResponse());
    $code = 200;
    $headers = [];
    $this->api->studiosIdInvitesPost('studio', 'en', null, $code, $headers);
    self::assertSame(Response::HTTP_CREATED, $code);
    self::assertSame('private, no-store', $headers['Cache-Control']);
  }

  #[Group('unit')]
  public function testStudiosIdDeleteReturnsUnauthorizedWhenUnauthenticated(): void
  {
    $studio = new Studio();
    $this->auth_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);

    $code = 200;
    $headers = [];
    $this->api->studiosIdDelete('studio', 'en', $code, $headers);
    self::assertSame(Response::HTTP_UNAUTHORIZED, $code);
  }

  #[Group('unit')]
  public function testStudiosIdDeleteDeletesWhenAuthenticatedAdmin(): void
  {
    $user = new User();
    $studio = new Studio();
    $this->auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->loader->method('loadVisibleStudio')->willReturn($studio);
    $this->loader->method('loadStudioUser')->willReturn((new StudioUser())->setRole(StudioUser::ROLE_ADMIN)->setStatus(StudioUser::STATUS_ACTIVE));

    $code = 200;
    $headers = [];
    $this->api->studiosIdDelete('studio', 'en', $code, $headers);
    self::assertSame(Response::HTTP_NO_CONTENT, $code);
  }
}
