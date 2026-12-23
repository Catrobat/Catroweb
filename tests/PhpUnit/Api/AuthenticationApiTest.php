<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\AuthenticationApi;
use App\Api\Services\Authentication\AuthenticationApiFacade;
use App\Api\Services\Authentication\AuthenticationApiProcessor;
use App\Api\Services\Authentication\AuthenticationRequestValidator;
use App\Api\Services\Authentication\AuthenticationResponseManager;
use App\DB\Entity\User\User;
use App\Security\Authentication\RestoreCredentials\RestoreCredentialService;
use OpenAPI\Server\Model\ErrorResponse;
use OpenAPI\Server\Model\JWTResponse;
use OpenAPI\Server\Model\LoginRequest;
use OpenAPI\Server\Model\OAuthLoginRequest;
use OpenAPI\Server\Model\RefreshRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @internal
 */
#[CoversClass(AuthenticationApi::class)]
final class AuthenticationApiTest extends TestCase
{
  protected AuthenticationApi $authentication_api;

  protected Stub&AuthenticationApiFacade $facade;

  /**
   * @throws Exception
   */
  #[\Override]
  protected function setUp(): void
  {
    $this->facade = $this->createStub(AuthenticationApiFacade::class);
    $this->authentication_api = new AuthenticationApi(
      $this->facade,
      new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage()),
      $this->createStub(RequestStack::class),
      $this->createStub(RestoreCredentialService::class),
      new RateLimiterFactory(['id' => 'restore', 'policy' => 'no_limit'], new InMemoryStorage()),
    );
  }

  #[Group('unit')]
  public function testAuthenticationGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->authentication_api->authenticationGet($response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testAuthenticationPost(): void
  {
    $response_code = 200;
    $response_headers = [];

    $login_request = $this->createStub(LoginRequest::class);
    $this->authentication_api->authenticationPost($login_request, $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testAuthenticationDelete(): void
  {
    $response_code = 200;
    $response_headers = [];

    $processor = $this->createStub(AuthenticationApiProcessor::class);
    $processor->method('deleteRefreshToken')->willReturn(true);
    $this->facade->method('getProcessor')->willReturn($processor);

    $this->authentication_api->authenticationDelete('', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testOauthLoginRefusesASuspendedAccount(): void
  {
    $user = new User();
    $user->setEnabled(true);
    $validator = $this->createStub(AuthenticationRequestValidator::class);
    $validator->method('verify')->willReturn(['id' => '1']);
    $processor = $this->createStub(AuthenticationApiProcessor::class);
    $processor->method('connectUserToAccount')->willReturn($user);
    $response_manager = $this->createStub(AuthenticationResponseManager::class);
    $response_manager->method('createOAuthPostResponse')->willReturn(new JWTResponse());
    $this->facade->method('getRequestValidator')->willReturn($validator);
    $this->facade->method('getProcessor')->willReturn($processor);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $response_code = 0;
    $response_headers = [];
    $request = new OAuthLoginRequest(['id_token' => 'token', 'resource_owner' => 'google']);

    $this->assertInstanceOf(JWTResponse::class, $this->authentication_api->authenticationOauthPost($request, $response_code, $response_headers));
    $this->assertSame(Response::HTTP_OK, $response_code);

    $user->setProfileHidden(true);
    $this->assertSame(
      ['code' => 401, 'message' => 'Account suspended.', 'error_code' => 'account_suspended'],
      $this->authentication_api->authenticationOauthPost($request, $response_code, $response_headers)
    );
    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
  }

  /**
   * @throws \Exception
   */
  #[Group('unit')]
  public function testOauthLoginRefusesADisabledAccount(): void
  {
    $user = new User();
    $user->setEnabled(false);
    $validator = $this->createStub(AuthenticationRequestValidator::class);
    $validator->method('verify')->willReturn(['id' => '1']);
    $processor = $this->createMock(AuthenticationApiProcessor::class);
    $processor->expects($this->once())->method('connectUserToAccount')->willReturn($user);
    $processor->expects($this->never())->method('createJWTByUser');
    $processor->expects($this->never())->method('createRefreshTokenByUser');
    $this->facade->method('getRequestValidator')->willReturn($validator);
    $this->facade->method('getProcessor')->willReturn($processor);

    $response_code = 0;
    $response_headers = [];

    $this->assertNull($this->authentication_api->authenticationOauthPost(new OAuthLoginRequest(), $response_code, $response_headers));
    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testAuthenticationRefreshPost(): void
  {
    $response_code = 200;
    $response_headers = [];

    $refresh_request = $this->createStub(RefreshRequest::class);
    $this->authentication_api->authenticationRefreshPost($refresh_request, $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);
  }

  /**
   * @throws \Exception
   */
  #[Group('unit')]
  public function testAuthenticationOauthPostAnswersWithTheStatusOfARefusedAccount(): void
  {
    $response_code = 200;
    $response_headers = [];

    $validator = $this->createStub(AuthenticationRequestValidator::class);
    $validator->method('verify')->willReturn(['id' => 'g-1', 'email' => 'someone@example.com']);
    $processor = $this->createStub(AuthenticationApiProcessor::class);
    $processor->method('connectUserToAccount')->willThrowException(new HttpException(Response::HTTP_UNAUTHORIZED, 'Not verified.'));
    $this->facade->method('getRequestValidator')->willReturn($validator);
    $this->facade->method('getProcessor')->willReturn($processor);

    $response = $this->authentication_api->authenticationOauthPost(new OAuthLoginRequest(), $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
    $this->assertInstanceOf(ErrorResponse::class, $response);
    $error = $response->getError();
    $this->assertNotNull($error);
    $this->assertSame('unauthorized', $error->getType());
    $this->assertSame('Not verified.', $error->getMessage());
  }
}
