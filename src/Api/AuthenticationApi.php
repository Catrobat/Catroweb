<?php

declare(strict_types=1);

namespace App\Api;

use App\Api\Exceptions\ApiErrorResponse;
use App\Api\Services\Authentication\AuthenticationApiFacade;
use App\Api\Services\Base\AbstractApiController;
use App\DB\Entity\User\User;
use App\Security\Authentication\RestoreCredentials\RestoreCredentialService;
use App\Security\Authentication\SuspensionAuthenticationFailureEventListener;
use OpenAPI\Server\Api\AuthenticationApiInterface;
use OpenAPI\Server\Model\JWTResponse;
use OpenAPI\Server\Model\LoginRequest;
use OpenAPI\Server\Model\OAuthLoginRequest;
use OpenAPI\Server\Model\RefreshRequest;
use OpenAPI\Server\Model\RestoreCredentialHandoffExchangeRequest;
use OpenAPI\Server\Model\RestoreCredentialHandoffRequest;
use OpenAPI\Server\Model\RestoreCredentialHandoffResponse;
use OpenAPI\Server\Model\RestoreCredentialResponse;
use OpenAPI\Server\Model\RestoreCredentialRevokeRequest;
use OpenAPI\Server\Model\WebAuthnCredential;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface as RateLimiterFactory;

class AuthenticationApi extends AbstractApiController implements AuthenticationApiInterface
{
  use RateLimitTrait;

  public function __construct(
    private readonly AuthenticationApiFacade $facade,
    private readonly RateLimiterFactory $authBurstLimiter,
    private readonly RequestStack $request_stack,
    private readonly RestoreCredentialService $restore_credentials,
    private readonly RateLimiterFactory $restoreCredentialsBurstLimiter,
  ) {
  }

  #[\Override]
  public function authenticationGet(int &$responseCode, array &$responseHeaders): void
  {
    // Check Token is handled by LexikJWTAuthenticationBundle
    // Successful requests are passed to this method.
    $responseCode = Response::HTTP_OK;
  }

  #[\Override]
  public function authenticationPost(LoginRequest $login_request, int &$responseCode, array &$responseHeaders): JWTResponse
  {
    // Login Process & token creation is handled by LexikJWTAuthenticationBundle
    // Successful requests are NOT passed to this method. This method will never be called.
    // The AuthenticationController:authenticatePostAction will only be used when Request was invalid.
    $responseCode = Response::HTTP_OK;

    return new JWTResponse();
  }

  #[\Override]
  public function authenticationDelete(string $x_refresh, int &$responseCode, array &$responseHeaders): void
  {
    $this->facade->getResponseManager()->addClearedAuthenticationCookiesToHeader($responseHeaders);

    if ($this->facade->getProcessor()->deleteRefreshToken($x_refresh)) {
      $responseCode = Response::HTTP_OK;

      return;
    }

    $responseCode = Response::HTTP_UNAUTHORIZED;
  }

  #[\Override]
  public function authenticationRefreshPost(RefreshRequest $refresh_request, int &$responseCode, array &$responseHeaders): JWTResponse
  {
    // Refresh token process is handled by JWTRefreshTokenBundle
    // Successful requests are NOT passed to this method. This method will never be called.
    $responseCode = Response::HTTP_OK;

    return new JWTResponse();
  }

  /**
   * @throws \Exception
   */
  #[\Override]
  public function authenticationOauthPost(OAuthLoginRequest $o_auth_login_request, int &$responseCode, array &$responseHeaders): array|object|null
  {
    $ip = $this->request_stack->getCurrentRequest()?->getClientIp() ?? 'unknown';
    if (null === $this->checkIpRateLimit($ip, $this->authBurstLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $resource_owner = $o_auth_login_request->getResourceOwner() ?? '';
    $id_token = $o_auth_login_request->getIdToken() ?? '';

    try {
      $payload = $this->facade->getRequestValidator()->verify($resource_owner, $id_token);
    } catch (\InvalidArgumentException) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return new JWTResponse();
    }

    if (null === $payload) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    try {
      $user = $this->facade->getProcessor()->connectUserToAccount($payload, $resource_owner);
    } catch (HttpExceptionInterface $exception) {
      // The generated controller would answer 500.
      $responseCode = $exception->getStatusCode();

      return ApiErrorResponse::createModel($responseCode, ApiErrorResponse::httpStatusToErrorType($responseCode), $exception->getMessage());
    }

    if (!$user->isEnabled()) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return null;
    }

    // Same answer as the app's password login.
    if ($user->getProfileHidden()) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return SuspensionAuthenticationFailureEventListener::RESPONSE_BODY;
    }

    $token = $this->facade->getProcessor()->createJWTByUser($user);
    $refresh_token = $this->facade->getProcessor()->createRefreshTokenByUser($user);
    $responseCode = Response::HTTP_OK;

    return $this->facade->getResponseManager()->createOAuthPostResponse($token, $refresh_token);
  }

  // Android restore credentials: see RestoreCredentialService. The verify routes read the raw body, as the
  // WebAuthn library needs every field the app sent (clientExtensionResults too), not just the ones the model maps.

  #[\Override]
  public function restoreCredentialsRegistrationOptionsPost(int &$responseCode, array &$responseHeaders): array|object|null
  {
    return $this->restoreCredentialCall($responseCode, $responseHeaders, Response::HTTP_OK, false,
      fn (): array => $this->restore_credentials->registrationOptions($this->requireUser()));
  }

  #[\Override]
  public function restoreCredentialsRegistrationVerifyPost(WebAuthnCredential $web_authn_credential, int &$responseCode, array &$responseHeaders): array|object|null
  {
    return $this->restoreCredentialCall($responseCode, $responseHeaders, Response::HTTP_CREATED, false,
      fn (): RestoreCredentialResponse => new RestoreCredentialResponse(['credential_id' => $this->restore_credentials->register($this->requireUser(), $this->rawBody())]));
  }

  #[\Override]
  public function restoreCredentialsSignInOptionsPost(int &$responseCode, array &$responseHeaders): array|object|null
  {
    return $this->restoreCredentialCall($responseCode, $responseHeaders, Response::HTTP_OK, true,
      fn (): array => $this->restore_credentials->signInOptions());
  }

  #[\Override]
  public function restoreCredentialsSignInVerifyPost(WebAuthnCredential $web_authn_credential, int &$responseCode, array &$responseHeaders): array|object|null
  {
    return $this->restoreCredentialCall($responseCode, $responseHeaders, Response::HTTP_OK, true,
      fn (): JWTResponse => $this->createSession($this->restore_credentials->signIn($this->rawBody())));
  }

  #[\Override]
  public function restoreCredentialsRevokePost(RestoreCredentialRevokeRequest $restore_credential_revoke_request, int &$responseCode, array &$responseHeaders): void
  {
    $this->restoreCredentialCall($responseCode, $responseHeaders, Response::HTTP_NO_CONTENT, false, function () use ($restore_credential_revoke_request): null {
      $this->restore_credentials->revoke($this->requireUser(), (string) $restore_credential_revoke_request->getCredentialId());

      return null;
    });
  }

  #[\Override]
  public function restoreCredentialsHandoffPost(RestoreCredentialHandoffRequest $restore_credential_handoff_request, int &$responseCode, array &$responseHeaders): array|object|null
  {
    return $this->restoreCredentialCall($responseCode, $responseHeaders, Response::HTTP_CREATED, false, function () use ($restore_credential_handoff_request): RestoreCredentialHandoffResponse {
      // Only a web session (BEARER cookie) hands over; an app that sends its own bearer token already has a session.
      if (null !== $this->request_stack->getCurrentRequest()?->headers->get('Authorization')) {
        throw new UnauthorizedHttpException('', 'A handoff needs a web session.');
      }

      $code = $this->restore_credentials->createHandoff($this->requireUser(), (string) $restore_credential_handoff_request->getCodeChallenge());

      return new RestoreCredentialHandoffResponse(['handoff_code' => $code, 'expires_in' => RestoreCredentialService::HANDOFF_TTL]);
    });
  }

  #[\Override]
  public function restoreCredentialsHandoffExchangePost(RestoreCredentialHandoffExchangeRequest $restore_credential_handoff_exchange_request, int &$responseCode, array &$responseHeaders): array|object|null
  {
    return $this->restoreCredentialCall($responseCode, $responseHeaders, Response::HTTP_OK, true,
      fn (): JWTResponse => $this->createSession($this->restore_credentials->redeemHandoff(
        (string) $restore_credential_handoff_exchange_request->getHandoffCode(),
        (string) $restore_credential_handoff_exchange_request->getCodeVerifier(),
      )));
  }

  /**
   * Runs a restore-credential call: never cached, rate limited per IP when anonymous, and the service's HTTP errors
   * become ErrorResponses. Exceptions never reach the generated controller, whose 500 would echo their message.
   *
   * @param array<string, string> $responseHeaders
   * @param \Closure(): mixed     $call
   */
  private function restoreCredentialCall(int &$responseCode, array &$responseHeaders, int $success_code, bool $anonymous, \Closure $call): mixed
  {
    $responseHeaders['Cache-Control'] = 'no-store';

    if ($anonymous) {
      $ip = $this->request_stack->getCurrentRequest()?->getClientIp() ?? 'unknown';
      if (null === $this->checkIpRateLimit($ip, $this->restoreCredentialsBurstLimiter)) {
        $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

        return ApiErrorResponse::createModel($responseCode, 'too_many_requests', 'Too many requests.');
      }
    }

    try {
      $result = $call();
      $responseCode = $success_code;

      return $result;
    } catch (HttpExceptionInterface $exception) {
      $responseCode = $exception->getStatusCode();
      $type = Response::HTTP_SERVICE_UNAVAILABLE === $responseCode ? 'service_unavailable' : ApiErrorResponse::httpStatusToErrorType($responseCode);

      return ApiErrorResponse::createModel($responseCode, $type, $exception->getMessage());
    }
  }

  private function requireUser(): User
  {
    return $this->facade->getAuthenticationManager()->getAuthenticatedUser()
      ?? throw new UnauthorizedHttpException('', 'Not signed in.');
  }

  private function rawBody(): string
  {
    return (string) $this->request_stack->getCurrentRequest()?->getContent();
  }

  /**
   * A fresh session of its own: refresh tokens rotate on use, so two installations must never share one.
   */
  private function createSession(User $user): JWTResponse
  {
    if (!$user->isEnabled()) {
      throw new UnauthorizedHttpException('', RestoreCredentialService::FAILED);
    }

    $processor = $this->facade->getProcessor();

    return $this->facade->getResponseManager()->createOAuthPostResponse($processor->createJWTByUser($user), $processor->createRefreshTokenByUser($user));
  }
}
