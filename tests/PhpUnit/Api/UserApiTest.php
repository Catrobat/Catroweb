<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\Services\AuthenticationManager;
use App\Api\Services\Studio\StudioApiLoader;
use App\Api\Services\Studio\StudioResponseManager;
use App\Api\Services\User\UserApiFacade;
use App\Api\Services\User\UserApiLoader;
use App\Api\Services\User\UserApiProcessor;
use App\Api\Services\User\UserRequestValidator;
use App\Api\Services\User\UserResponseManager;
use App\Api\Services\ValidationWrapper;
use App\Api\UsersApi;
use App\DB\Entity\User\User;
use App\Security\Captcha\CaptchaVerifier;
use App\User\UserDataExporter;
use OpenAPI\Server\Model\BasicUserDataResponse;
use OpenAPI\Server\Model\ErrorResponse;
use OpenAPI\Server\Model\ExtendedUserDataResponse;
use OpenAPI\Server\Model\JWTResponse;
use OpenAPI\Server\Model\RegisterRequest;
use OpenAPI\Server\Model\ResetPasswordRequest;
use OpenAPI\Server\Model\UpdateUserRequest;
use OpenAPI\Server\Model\UsersListResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @internal
 */
#[CoversClass(UsersApi::class)]
final class UserApiTest extends TestCase
{
  protected UsersApi $object;

  protected Stub&UserApiFacade $facade;

  /**
   * @throws Exception
   */
  #[\Override]
  protected function setUp(): void
  {
    $this->facade = $this->createStub(UserApiFacade::class);

    // Setup ResponseManager stub
    $response_manager = $this->createStub(UserResponseManager::class);
    $response_manager->method('createExtendedUserDataResponse')->willReturn($this->createStub(ExtendedUserDataResponse::class));
    $response_manager->method('createUserProfileResponse')->willReturn($this->createStub(BasicUserDataResponse::class));
    $response_manager->method('createUsersListResponse')->willReturn($this->createStub(UsersListResponse::class));
    $response_manager->method('createUserRegisteredResponse')->willReturn($this->createStub(JWTResponse::class));
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    // Setup Processor stub
    $processor = $this->createStub(UserApiProcessor::class);
    $processor->method('registerUser')->willReturn($this->createStub(User::class));
    $this->facade->method('getProcessor')->willReturn($processor);

    // Setup AuthenticationManager stub
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $authentication_manager->method('createAuthenticationTokenFromUser')->willReturn('token');
    $authentication_manager->method('createRefreshTokenByUser')->willReturn('refresh_token');
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $captchaVerifier = $this->createStub(CaptchaVerifier::class);
    $captchaVerifier->method('verify')->willReturn(['success' => true, 'result' => 'test-auto-pass']);

    $this->object = new UsersApi(
      $this->facade,
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration_attempt'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_password_reset'),
      $this->createNoLimitRateLimiterFactory('phpunit_data_export_daily'),
      $this->createNoLimitRateLimiterFactory('phpunit_account_change_burst'),
      $this->createNoLimitRateLimiterFactory('phpunit_email_change_daily'),
      new RequestStack(),
      $captchaVerifier,
      $this->createStub(UserDataExporter::class),
      $this->createStub(StudioApiLoader::class),
      $this->createStub(StudioResponseManager::class),
      $this->createStub(\App\Security\Authentication\PasswordSessionService::class),
    );
  }

  private function createNoLimitRateLimiterFactory(string $id): RateLimiterFactory
  {
    return new RateLimiterFactory(
      [
        'id' => $id,
        'policy' => 'no_limit',
      ],
      new InMemoryStorage(),
    );
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserPostDryRun(): void
  {
    $response_code = 200;
    $response_headers = [];

    $request_validator = $this->createStub(UserRequestValidator::class);
    $validator_wrapper = $this->createStub(ValidationWrapper::class);
    $validator_wrapper->method('hasError')->willReturn(false);
    $request_validator->method('validateRegistration')->willReturn($validator_wrapper);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $register_request = $this->createStub(RegisterRequest::class);
    $register_request->method('isDryRun')->willReturn(true);

    $response = $this->object->usersPost($register_request, 'de', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_NO_CONTENT, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserPostValidationError(): void
  {
    $response_code = 200;
    $response_headers = [];

    $request_validator = $this->createStub(UserRequestValidator::class);
    $validator_wrapper = $this->createStub(ValidationWrapper::class);
    $validator_wrapper->method('hasError')->willReturn(true);
    $request_validator->method('validateRegistration')->willReturn($validator_wrapper);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $register_request = $this->createStub(RegisterRequest::class);

    $response = $this->object->usersPost($register_request, 'de', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);

    $this->assertInstanceOf(ErrorResponse::class, $response);
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserPost(): void
  {
    $response_code = 200;
    $response_headers = [];

    $request_validator = $this->createStub(UserRequestValidator::class);
    $validator_wrapper = $this->createStub(ValidationWrapper::class);
    $validator_wrapper->method('hasError')->willReturn(false);
    $request_validator->method('validateRegistration')->willReturn($validator_wrapper);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $register_request = $this->createStub(RegisterRequest::class);
    $register_request->method('isDryRun')->willReturn(false);

    $response = $this->object->usersPost($register_request, 'de', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_CREATED, $response_code);

    $this->assertInstanceOf(JWTResponse::class, $response);
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserPostCountsOnlyValidAttemptsTowardsTheRegistrationLimit(): void
  {
    // Invalid, dry run, created, over the limit.
    $object = $this->createRegistrationApi(attempts: 10, registrations: 1, errors: [true, false, false, false]);

    $this->assertSame([
      Response::HTTP_UNPROCESSABLE_ENTITY,
      Response::HTTP_NO_CONTENT,
      Response::HTTP_CREATED,
      Response::HTTP_TOO_MANY_REQUESTS,
    ], $this->register($object, [false, true, false, false]));
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserPostLimitsAttemptsBeforeValidation(): void
  {
    $object = $this->createRegistrationApi(attempts: 2, registrations: 10, errors: [true, false]);

    $this->assertSame([
      Response::HTTP_UNPROCESSABLE_ENTITY,
      Response::HTTP_NO_CONTENT,
      Response::HTTP_TOO_MANY_REQUESTS,
      Response::HTTP_TOO_MANY_REQUESTS,
    ], $this->register($object, [false, true, false, true]));
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserPostCountsFailedCaptchasTowardsTheRegistrationLimit(): void
  {
    $object = $this->createRegistrationApi(attempts: 10, registrations: 1, errors: [false, false], captcha_success: false);

    $this->assertSame([Response::HTTP_FORBIDDEN, Response::HTTP_TOO_MANY_REQUESTS], $this->register($object, [false, false]));
  }

  /**
   * @param list<bool> $errors whether validation fails, one entry per expected validation
   */
  private function createRegistrationApi(int $attempts, int $registrations, array $errors, bool $captcha_success = true): UsersApi
  {
    $wrappers = array_map(static fn (bool $error): ValidationWrapper => $error ? (new ValidationWrapper())->addError('taken', 'username') : new ValidationWrapper(), $errors);
    $request_validator = $this->createMock(UserRequestValidator::class);
    $request_validator->expects($this->exactly(\count($errors)))->method('validateRegistration')->willReturnOnConsecutiveCalls(...$wrappers);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $captcha_verifier = $this->createStub(CaptchaVerifier::class);
    $captcha_verifier->method('verify')->willReturn(['success' => $captcha_success, 'result' => 'test']);

    $limiter = static fn (string $id, int $limit): RateLimiterFactory => new RateLimiterFactory(['id' => $id, 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 day'], new InMemoryStorage());

    return new UsersApi(
      $this->facade,
      $limiter('phpunit_registration_attempt', $attempts),
      $limiter('phpunit_registration', $registrations),
      $this->createNoLimitRateLimiterFactory('phpunit_password_reset'),
      $this->createNoLimitRateLimiterFactory('phpunit_data_export_daily'),
      $this->createNoLimitRateLimiterFactory('phpunit_account_change_burst'),
      $this->createNoLimitRateLimiterFactory('phpunit_email_change_daily'),
      new RequestStack(),
      $captcha_verifier,
      $this->createStub(UserDataExporter::class),
      $this->createStub(StudioApiLoader::class),
      $this->createStub(StudioResponseManager::class),
      $this->createStub(\App\Security\Authentication\PasswordSessionService::class),
    );
  }

  /**
   * @param list<bool> $dry_runs one request per entry
   *
   * @return list<int> the status codes
   */
  private function register(UsersApi $object, array $dry_runs): array
  {
    $statuses = [];
    foreach ($dry_runs as $dry_run) {
      $response_code = 200;
      $response_headers = [];
      $object->usersPost(new RegisterRequest(['dry_run' => $dry_run]), 'en', $response_code, $response_headers);
      $statuses[] = $response_code;
    }

    return $statuses;
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserDelete(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $this->object->usersMeDelete($response_code, $response_headers);

    $this->assertEquals(Response::HTTP_NO_CONTENT, $response_code);
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $this->object->usersMeGet($response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserIdGetNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(UserApiLoader::class);
    $loader->method('findUserByID')->willReturn(null);
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->object->usersIdGet('id', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserIdGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(UserApiLoader::class);
    $loader->method('findUserByID')->willReturn($this->createStub(User::class));
    $loader->method('canAccessProfile')->willReturn(true);
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->object->usersIdGet('id', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);

    $this->assertInstanceOf(BasicUserDataResponse::class, $response);
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUsersSearchGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(UserApiLoader::class);
    $loader->method('searchUsersPage')->willReturn(['items' => [], 'has_more' => false]);
    $this->facade->method('getLoader')->willReturn($loader);

    $this->object->usersSearchGet('query', 20, null, '', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);
  }

  #[Group('unit')]
  #[DataProvider('provideOversizedSearchQueries')]
  public function testUsersSearchGetRejectsOversizedQueriesBeforeSearching(string $query): void
  {
    $loader = $this->createMock(UserApiLoader::class);
    $loader->expects($this->never())->method('searchUsersPage');
    $this->facade->method('getLoader')->willReturn($loader);
    $response_code = 200;
    $response_headers = [];

    $response = $this->object->usersSearchGet($query, 20, null, '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertInstanceOf(ErrorResponse::class, $response);
    $this->assertSame('invalid_query', $response->getError()?->getType());
  }

  public static function provideOversizedSearchQueries(): \Generator
  {
    yield '201 characters' => [str_repeat('界', 201)];
    yield '21 words' => [str_repeat("cat\t", 20).'jump'];
  }

  #[Group('unit')]
  public function testUsersSearchGetSearchesForTheNormalizedQuery(): void
  {
    $loader = $this->createMock(UserApiLoader::class);
    $loader->expects($this->once())
      ->method('searchUsersPage')
      ->with('cat jump', 20, 0)
      ->willReturn(['items' => [], 'has_more' => false])
    ;
    $this->facade->method('getLoader')->willReturn($loader);
    $response_code = 200;
    $response_headers = [];

    $this->object->usersSearchGet("  cat \t jump ", 20, null, '', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserPutDryRun(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);
    $request_validator = $this->createStub(UserRequestValidator::class);
    $validator_wrapper = $this->createStub(ValidationWrapper::class);
    $validator_wrapper->method('hasError')->willReturn(false);
    $request_validator->method('validateUpdateRequest')->willReturn($validator_wrapper);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $update_user_request = $this->createStub(UpdateUserRequest::class);
    $update_user_request->method('isDryRun')->willReturn(true);

    $response = $this->object->usersMePatch($update_user_request, 'de', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_NO_CONTENT, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserPutValidationError(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);
    $request_validator = $this->createStub(UserRequestValidator::class);
    $validator_wrapper = $this->createStub(ValidationWrapper::class);
    $validator_wrapper->method('hasError')->willReturn(true);
    $request_validator->method('validateUpdateRequest')->willReturn($validator_wrapper);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $update_user_request = $this->createStub(UpdateUserRequest::class);

    $response = $this->object->usersMePatch($update_user_request, 'de', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);

    $this->assertInstanceOf(ErrorResponse::class, $response);
  }

  /**
   * @throws \Exception
   * @throws Exception
   */
  #[Group('unit')]
  public function testUserPut(): void
  {
    $response_code = 200;
    $response_headers = [];

    $request_validator = $this->createStub(UserRequestValidator::class);
    $validator_wrapper = $this->createStub(ValidationWrapper::class);
    $validator_wrapper->method('hasError')->willReturn(false);
    $request_validator->method('validateUpdateRequest')->willReturn($validator_wrapper);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));
    $this->facade->method('getRequestValidator')->willReturn($request_validator);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $update_user_request = $this->createStub(UpdateUserRequest::class);
    $update_user_request->method('isDryRun')->willReturn(false);

    $response = $this->object->usersMePatch($update_user_request, 'de', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_NO_CONTENT, $response_code);

    $this->assertNull($response);
  }

  #[Group('unit')]
  public function testUserPatchLimitsEmailChangesOnly(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $user->method('getEmail')->willReturn('old@catrobat.org');
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $validator_wrapper = $this->createStub(ValidationWrapper::class);
    $validator_wrapper->method('hasError')->willReturn(false);
    $request_validator = $this->createStub(UserRequestValidator::class);
    $request_validator->method('validateUpdateRequest')->willReturn($validator_wrapper);
    $facade = $this->createStub(UserApiFacade::class);
    $facade->method('getAuthenticationManager')->willReturn($authentication_manager);
    $facade->method('getRequestValidator')->willReturn($request_validator);
    $facade->method('getProcessor')->willReturn($this->createStub(UserApiProcessor::class));

    $object = new UsersApi(
      $facade,
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration_attempt'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_password_reset'),
      $this->createNoLimitRateLimiterFactory('phpunit_data_export_daily'),
      $this->createNoLimitRateLimiterFactory('phpunit_account_change_burst'),
      new RateLimiterFactory(['id' => 'phpunit_email_change_daily', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 day'], new InMemoryStorage()),
      new RequestStack(),
      $this->createStub(CaptchaVerifier::class),
      $this->createStub(UserDataExporter::class),
      $this->createStub(StudioApiLoader::class),
      $this->createStub(StudioResponseManager::class),
      $this->createStub(\App\Security\Authentication\PasswordSessionService::class),
    );

    $change_email = new UpdateUserRequest(['email' => 'new@catrobat.org']);
    $same_email = new UpdateUserRequest(['email' => 'old@catrobat.org']);
    $statuses = [];
    foreach ([$change_email, $change_email, $same_email] as $request) {
      $response_code = 200;
      $response_headers = [];
      $object->usersMePatch($request, 'en', $response_code, $response_headers);
      $statuses[] = $response_code;
    }

    $this->assertSame([Response::HTTP_NO_CONTENT, Response::HTTP_TOO_MANY_REQUESTS, Response::HTTP_NO_CONTENT], $statuses);
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  #[DataProvider('provideAccountChanges')]
  public function testAccountChangesAreLimited(array $change): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $user->method('getEmail')->willReturn('old@catrobat.org');
    $user->method('getUsername')->willReturn('old');
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $validator_wrapper = $this->createStub(ValidationWrapper::class);
    $validator_wrapper->method('hasError')->willReturn(true);
    $request_validator = $this->createMock(UserRequestValidator::class);
    // Once for the first change, once for the update that changes neither name, email nor password.
    $request_validator->expects($this->exactly(2))->method('validateUpdateRequest')->willReturn($validator_wrapper);
    $facade = $this->createStub(UserApiFacade::class);
    $facade->method('getAuthenticationManager')->willReturn($authentication_manager);
    $facade->method('getRequestValidator')->willReturn($request_validator);
    $facade->method('getProcessor')->willReturn($this->createStub(UserApiProcessor::class));
    $facade->method('getResponseManager')->willReturn($this->createStub(UserResponseManager::class));

    $object = new UsersApi(
      $facade,
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration_attempt'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_password_reset'),
      $this->createNoLimitRateLimiterFactory('phpunit_data_export_daily'),
      new RateLimiterFactory(['id' => 'phpunit_account_change_burst', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 day'], new InMemoryStorage()),
      $this->createNoLimitRateLimiterFactory('phpunit_email_change_daily'),
      new RequestStack(),
      $this->createStub(CaptchaVerifier::class),
      $this->createStub(UserDataExporter::class),
      $this->createStub(StudioApiLoader::class),
      $this->createStub(StudioResponseManager::class),
      $this->createStub(\App\Security\Authentication\PasswordSessionService::class),
    );

    $statuses = [];
    foreach ([$change, $change, ['email' => 'old@catrobat.org', 'username' => 'old', 'about' => 'hi']] as $data) {
      $response_code = 200;
      $response_headers = [];
      $object->usersMePatch(new UpdateUserRequest($data), 'en', $response_code, $response_headers);
      $statuses[] = $response_code;
    }

    $this->assertSame([Response::HTTP_UNPROCESSABLE_ENTITY, Response::HTTP_TOO_MANY_REQUESTS, Response::HTTP_UNPROCESSABLE_ENTITY], $statuses);
  }

  /**
   * @return iterable<string, array{array<string, mixed>}>
   */
  public static function provideAccountChanges(): iterable
  {
    yield 'email, dry run' => [['email' => 'new@catrobat.org', 'dry_run' => true]];
    yield 'username' => [['username' => 'new']];
    yield 'password' => [['password' => 'new-password', 'current_password' => 'old-password']];
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUserPostCaptchaFailure(): void
  {
    $response_code = 200;
    $response_headers = [];

    $request_validator = $this->createStub(UserRequestValidator::class);
    $validator_wrapper = $this->createStub(ValidationWrapper::class);
    $validator_wrapper->method('hasError')->willReturn(false);
    $request_validator->method('validateRegistration')->willReturn($validator_wrapper);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $captchaVerifier = $this->createStub(CaptchaVerifier::class);
    $captchaVerifier->method('verify')->willReturn(['success' => false, 'result' => 'verification-failed']);

    $object = new UsersApi(
      $this->facade,
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration_attempt'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_password_reset'),
      $this->createNoLimitRateLimiterFactory('phpunit_data_export_daily'),
      $this->createNoLimitRateLimiterFactory('phpunit_account_change_burst'),
      $this->createNoLimitRateLimiterFactory('phpunit_email_change_daily'),
      new RequestStack(),
      $captchaVerifier,
      $this->createStub(UserDataExporter::class),
      $this->createStub(StudioApiLoader::class),
      $this->createStub(StudioResponseManager::class),
      $this->createStub(\App\Security\Authentication\PasswordSessionService::class),
    );

    $register_request = $this->createStub(RegisterRequest::class);
    $register_request->method('isDryRun')->willReturn(false);

    $response = $object->usersPost($register_request, 'de', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_FORBIDDEN, $response_code);
    $this->assertSame('verification-failed', $response_headers['X-Captcha-Result']);
    $this->assertNull($response);
  }

  #[Group('unit')]
  public function testUsersMeDeleteAndGetReturnUnauthorizedWhenUnauthenticated(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);

    $processor = $this->createMock(UserApiProcessor::class);
    $processor->expects($this->never())->method('deleteUser');

    $response_manager = $this->createMock(UserResponseManager::class);
    $response_manager->expects($this->never())->method('createExtendedUserDataResponse');

    $facade = $this->createStub(UserApiFacade::class);
    $facade->method('getAuthenticationManager')->willReturn($authentication_manager);
    $facade->method('getProcessor')->willReturn($processor);
    $facade->method('getResponseManager')->willReturn($response_manager);

    $object = new UsersApi(
      $facade,
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration_attempt_unauth'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration_unauth'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_password_reset_unauth'),
      $this->createNoLimitRateLimiterFactory('phpunit_data_export_daily_unauth'),
      $this->createNoLimitRateLimiterFactory('phpunit_account_change_burst'),
      $this->createNoLimitRateLimiterFactory('phpunit_email_change_daily_unauth'),
      new RequestStack(),
      $this->createStub(CaptchaVerifier::class),
      $this->createStub(UserDataExporter::class),
      $this->createStub(StudioApiLoader::class),
      $this->createStub(StudioResponseManager::class),
      $this->createStub(\App\Security\Authentication\PasswordSessionService::class),
    );

    $delete_code = 200;
    $delete_headers = [];
    $object->usersMeDelete($delete_code, $delete_headers);
    $this->assertSame(Response::HTTP_UNAUTHORIZED, $delete_code);

    $get_code = 200;
    $get_headers = [];
    $get_response = $object->usersMeGet($get_code, $get_headers);
    $this->assertSame(Response::HTTP_UNAUTHORIZED, $get_code);
    $this->assertNull($get_response);
  }

  #[Group('unit')]
  public function testUsersResetPasswordPostSkipsDispatchWhenEmailIsNull(): void
  {
    $request_validator = $this->createStub(UserRequestValidator::class);
    $validator_wrapper = $this->createStub(ValidationWrapper::class);
    $validator_wrapper->method('hasError')->willReturn(false);
    $request_validator->method('validateResetPasswordRequest')->willReturn($validator_wrapper);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $captchaVerifier = $this->createStub(CaptchaVerifier::class);
    $captchaVerifier->method('verify')->willReturn(['success' => true, 'result' => 'ok']);

    $dispatcher = $this->createMock(\Symfony\Contracts\EventDispatcher\EventDispatcherInterface::class);
    $dispatcher->expects($this->never())->method('dispatch');
    $this->facade->method('getEventDispatcher')->willReturn($dispatcher);

    $object = new UsersApi(
      $this->facade,
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration_attempt_reset'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration_reset'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_password_reset_null'),
      $this->createNoLimitRateLimiterFactory('phpunit_data_export_daily_reset'),
      $this->createNoLimitRateLimiterFactory('phpunit_account_change_burst'),
      $this->createNoLimitRateLimiterFactory('phpunit_email_change_daily_reset'),
      new RequestStack(),
      $captchaVerifier,
      $this->createStub(UserDataExporter::class),
      $this->createStub(StudioApiLoader::class),
      $this->createStub(StudioResponseManager::class),
      $this->createStub(\App\Security\Authentication\PasswordSessionService::class),
    );

    $response_code = 200;
    $response_headers = [];
    $response = $object->usersResetPasswordPost(new ResetPasswordRequest([]), 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NO_CONTENT, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUsersResetPasswordPostCountsOnlyValidRequestsTowardsTheLimit(): void
  {
    // Invalid, accepted, over the limit.
    $this->assertSame([
      Response::HTTP_UNPROCESSABLE_ENTITY,
      Response::HTTP_NO_CONTENT,
      Response::HTTP_TOO_MANY_REQUESTS,
    ], $this->resetPasswordWithLimitOfOne([true, false, false]));
  }

  /**
   * @throws \Exception|Exception
   */
  #[Group('unit')]
  public function testUsersResetPasswordPostCountsFailedCaptchasTowardsTheLimit(): void
  {
    $this->assertSame([
      Response::HTTP_FORBIDDEN,
      Response::HTTP_TOO_MANY_REQUESTS,
    ], $this->resetPasswordWithLimitOfOne([false, false], captcha_success: false));
  }

  /**
   * @param list<bool> $errors whether validation fails, one request per entry
   *
   * @return list<int> the status codes
   */
  private function resetPasswordWithLimitOfOne(array $errors, bool $captcha_success = true): array
  {
    $wrappers = array_map(static fn (bool $error): ValidationWrapper => $error ? (new ValidationWrapper())->addError('invalid', 'email') : new ValidationWrapper(), $errors);
    $request_validator = $this->createStub(UserRequestValidator::class);
    $request_validator->method('validateResetPasswordRequest')->willReturnOnConsecutiveCalls(...$wrappers);
    $this->facade->method('getRequestValidator')->willReturn($request_validator);

    $captcha_verifier = $this->createStub(CaptchaVerifier::class);
    $captcha_verifier->method('verify')->willReturn(['success' => $captcha_success, 'result' => 'test']);

    $object = new UsersApi(
      $this->facade,
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration_attempt'),
      $this->createNoLimitRateLimiterFactory('phpunit_user_registration'),
      new RateLimiterFactory(['id' => 'phpunit_user_password_reset', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 day'], new InMemoryStorage()),
      $this->createNoLimitRateLimiterFactory('phpunit_data_export_daily'),
      $this->createNoLimitRateLimiterFactory('phpunit_account_change_burst'),
      $this->createNoLimitRateLimiterFactory('phpunit_email_change_daily'),
      new RequestStack(),
      $captcha_verifier,
      $this->createStub(UserDataExporter::class),
      $this->createStub(StudioApiLoader::class),
      $this->createStub(StudioResponseManager::class),
      $this->createStub(\App\Security\Authentication\PasswordSessionService::class),
    );

    $statuses = [];
    foreach ($errors as $_) {
      $response_code = 200;
      $response_headers = [];
      $object->usersResetPasswordPost(new ResetPasswordRequest([]), 'en', $response_code, $response_headers);
      $statuses[] = $response_code;
    }

    return $statuses;
  }
}
