<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Controller\Security;

use App\Application\Controller\Security\ParentPortalController;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\UserRepository;
use App\Security\Captcha\CaptchaVerifier;
use App\Security\ParentalConsent\ParentalConsentService;
use App\User\UserDataExporter;
use OpenAPI\Server\Model\UserDataExportResponse;
use OpenAPI\Server\Model\UserDataExportResponseCommentsInner;
use OpenAPI\Server\Model\UserDataExportResponseProfile;
use OpenAPI\Server\Model\UserDataExportResponseReportsInner;
use OpenAPI\Server\Service\JmsSerializer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\InvalidSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\Model\VerifyEmailSignatureComponents;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;
use Twig\Environment;

/**
 * @internal
 */
#[CoversClass(ParentPortalController::class)]
final class ParentPortalControllerTest extends TestCase
{
  private const string SESSION_KEY = 'parent_portal_verified';

  #[Group('unit')]
  public function testManageStoresTheVerifiedEmailInTheSession(): void
  {
    $expires = time() + 3600;
    $request = $this->createRequest('/parent/manage?email=Parent@Example.org&expires='.$expires);
    $consent_service = $this->createStub(ParentalConsentService::class);
    $consent_service->method('getChildrenByParentEmail')->willReturn([$this->createChild('Parent@Example.org')]);

    $response = $this->createController($consent_service)->manage($request);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $verified = $request->getSession()->get(self::SESSION_KEY);
    $this->assertIsArray($verified);
    $this->assertSame('Parent@Example.org', $verified['email']);
    $this->assertSame($expires, $verified['expires_at']);
  }

  #[Group('unit')]
  public function testManageStoresNothingForAnInvalidLink(): void
  {
    $request = $this->createRequest('/parent/manage?email=parent@example.org');

    $response = $this->createController(null, $this->createVerifyEmailHelper(new InvalidSignatureException()))->manage($request);

    $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
    $this->assertFalse($request->getSession()->has(self::SESSION_KEY));
  }

  #[Group('unit')]
  #[DataProvider('actionProvider')]
  public function testAnActionWithoutAVerifiedEmailIsDenied(string $action): void
  {
    $request = $this->createRequest('/parent/'.$action, 'POST');
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->never())->method('revokeConsent');
    $consent_service->expects($this->never())->method('confirmConsent');
    $consent_service->expects($this->never())->method('deleteChildAccount');
    $consent_service->expects($this->never())->method('logAction');

    $response = $this->createController($consent_service, null, $this->createChild('parent@example.org'))->{$action}($request, 'child-1');

    $this->assertDenied($response);
  }

  #[Group('unit')]
  #[DataProvider('actionProvider')]
  public function testAnActionForAChildWithAnotherParentEmailIsDenied(string $action): void
  {
    $request = $this->createRequest('/parent/'.$action, 'POST');
    $this->verifyParent($request, 'parent@example.org', time() + 3600);
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->never())->method('revokeConsent');
    $consent_service->expects($this->never())->method('confirmConsent');
    $consent_service->expects($this->never())->method('deleteChildAccount');
    $consent_service->expects($this->never())->method('logAction');

    // The parent email was changed after the manage page was opened.
    $response = $this->createController($consent_service, null, $this->createChild('other@example.org'))->{$action}($request, 'child-1');

    $this->assertDenied($response);
  }

  #[Group('unit')]
  #[DataProvider('actionProvider')]
  public function testAnActionForAChildWithoutParentEmailIsDenied(string $action): void
  {
    $request = $this->createRequest('/parent/'.$action, 'POST');
    $this->verifyParent($request, '', time() + 3600);
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->never())->method('deleteChildAccount');
    $consent_service->expects($this->never())->method('logAction');

    $response = $this->createController($consent_service, null, $this->createChild(null))->{$action}($request, 'child-1');

    $this->assertDenied($response);
  }

  #[Group('unit')]
  #[DataProvider('actionProvider')]
  public function testAnActionAfterTheLinkExpiredIsDenied(string $action): void
  {
    $request = $this->createRequest('/parent/'.$action, 'POST');
    $this->verifyParent($request, 'parent@example.org', time() - 1);
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->never())->method('deleteChildAccount');
    $consent_service->expects($this->never())->method('logAction');

    $response = $this->createController($consent_service, null, $this->createChild('parent@example.org'))->{$action}($request, 'child-1');

    $this->assertDenied($response);
  }

  /**
   * The four actions of the controller that act on a child.
   *
   * @return iterable<string, array{string}>
   */
  public static function actionProvider(): iterable
  {
    yield 'revoke' => ['revokeConsent'];
    yield 'grant' => ['grantConsent'];
    yield 'delete' => ['deleteAccount'];
    yield 'export' => ['requestExport'];
  }

  #[Group('unit')]
  public function testAnActionWithAnInvalidCsrfTokenIsStillDenied(): void
  {
    $request = $this->createRequest('/parent/delete', 'POST');
    $this->verifyParent($request, 'parent@example.org', time() + 3600);
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->never())->method('deleteChildAccount');

    $response = $this->createController($consent_service, null, $this->createChild('parent@example.org'), false)->deleteAccount($request, 'child-1');

    $this->assertDenied($response);
  }

  #[Group('unit')]
  public function testDeleteWithAMatchingEmailWorksIgnoringTheCase(): void
  {
    $request = $this->createRequest('/parent/delete', 'POST');
    $this->verifyParent($request, 'Parent@Example.org', time() + 3600);
    $child = $this->createChild('parent@EXAMPLE.org');
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->once())->method('deleteChildAccount')->with($child);

    $response = $this->createController($consent_service, null, $child)->deleteAccount($request, 'child-1');

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
  }

  #[Group('unit')]
  public function testRevokeGrantAndExportWithAMatchingEmailWork(): void
  {
    $child = $this->createChild('parent@example.org');

    $request = $this->createRequest('/parent/revoke', 'POST');
    $this->verifyParent($request, 'parent@example.org', time() + 3600);
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->once())->method('revokeConsent')->with($child);
    $this->assertSame(Response::HTTP_OK, $this->createController($consent_service, null, $child)->revokeConsent($request, 'child-1')->getStatusCode());

    $request = $this->createRequest('/parent/grant', 'POST');
    $this->verifyParent($request, 'parent@example.org', time() + 3600);
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->once())->method('confirmConsent')->with($child);
    $this->assertSame(Response::HTTP_OK, $this->createController($consent_service, null, $child)->grantConsent($request, 'child-1')->getStatusCode());

    $request = $this->createRequest('/parent/export', 'POST');
    $this->verifyParent($request, 'parent@example.org', time() + 3600);
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->once())->method('logAction')->with($child, 'data_export_requested');
    $response = $this->createController($consent_service, null, $child)->requestExport($request, 'child-1');
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
  }

  #[Group('unit')]
  public function testTheExportIsTheSharedDataExportWithTheMinorFlagAndWithoutReports(): void
  {
    $child = $this->createChild('parent@example.org');
    $request = $this->createRequest('/parent/export', 'POST');
    $this->verifyParent($request, 'parent@example.org', time() + 3600);
    $data_exporter = $this->createMock(UserDataExporter::class);
    $data_exporter->expects($this->once())->method('export')->with($child)->willReturn(new UserDataExportResponse([
      'profile' => new UserDataExportResponseProfile(['username' => 'Child']),
      'comments' => [new UserDataExportResponseCommentsInner(['text' => 'My comment'])],
      'reports' => [new UserDataExportResponseReportsInner(['note' => 'Confidential'])],
      'studios' => [],
    ]));

    $response = $this->createController(null, null, $child, true, $data_exporter)->requestExport($request, 'child-1');

    $this->assertSame(
      ['profile' => ['username' => 'Child', 'is_minor' => true], 'comments' => [['text' => 'My comment']], 'studios' => []],
      json_decode((string) $response->getContent(), true),
    );
  }

  /**
   * The controller calls validateEmailConfirmationFromRequest(), which the interface lacks and the final
   * VerifyEmailHelper has, so it can be neither stubbed nor mocked.
   */
  private function createVerifyEmailHelper(?VerifyEmailExceptionInterface $failure = null): VerifyEmailHelperInterface
  {
    return new class($failure) implements VerifyEmailHelperInterface {
      public function __construct(private readonly ?VerifyEmailExceptionInterface $failure)
      {
      }

      #[\Override]
      public function generateSignature(string $routeName, string $userId, string $userEmail, array $extraParams = []): VerifyEmailSignatureComponents
      {
        throw new \LogicException('Not used.');
      }

      #[\Override]
      public function validateEmailConfirmation(string $signedUrl, string $userId, string $userEmail): void
      {
        throw new \LogicException('Not used.');
      }

      public function validateEmailConfirmationFromRequest(Request $request, string $userId, string $userEmail): void
      {
        if ($this->failure instanceof VerifyEmailExceptionInterface) {
          throw $this->failure;
        }
      }
    };
  }

  private function assertDenied(Response $response): void
  {
    $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
    $this->assertSame('/app/parent', $response->headers->get('Location'));
  }

  private function verifyParent(Request $request, string $email, int $expires_at): void
  {
    $request->getSession()->set(self::SESSION_KEY, ['email' => $email, 'expires_at' => $expires_at]);
  }

  #[Group('unit')]
  public function testSendLinkDoesNotConsumeQuotaOnFailedCaptchaAndScopesLimitPerIpAndEmail(): void
  {
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->exactly(2))->method('sendManagementLink');

    $captcha_verifier = $this->createStub(CaptchaVerifier::class);
    $captcha_verifier->method('verify')->willReturnCallback(
      static fn (string $token): array => ['success' => 'valid-token' === $token]
    );

    $limiter_factory = new RateLimiterFactory(
      ['id' => 'parent_portal_daily', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '24 hours'],
      new InMemoryStorage(),
    );

    $ip_limiter_factory = new RateLimiterFactory(
      ['id' => 'parent_portal_ip_daily', 'policy' => 'sliding_window', 'limit' => 10, 'interval' => '24 hours'],
      new InMemoryStorage(),
    );

    $controller = new ParentPortalController(
      $consent_service,
      $this->createVerifyEmailHelper(),
      $this->createStub(UserRepository::class),
      $captcha_verifier,
      new NullLogger(),
      $limiter_factory,
      $ip_limiter_factory,
      $this->createStub(UserDataExporter::class),
      new JmsSerializer(),
      $this->createTranslator(),
    );

    $post = static function (string $email, string $token): Request {
      $request = Request::create(
        '/parent/send-link',
        'POST',
        server: ['REMOTE_ADDR' => '198.51.100.10'],
        content: (string) json_encode(['email' => $email, 'captcha_token' => $token]),
      );
      $request->setSession(new Session(new MockArraySessionStorage()));

      return $request;
    };

    // Failed captcha must not consume the daily quota for parent1@example.org.
    $this->assertSame(Response::HTTP_FORBIDDEN, $controller->sendLink($post('parent1@example.org', 'bad-token'))->getStatusCode());
    $this->assertSame(Response::HTTP_NO_CONTENT, $controller->sendLink($post('parent1@example.org', 'valid-token'))->getStatusCode());

    // A second request for the same IP + email is rate-limited, while a different email on the same IP succeeds.
    $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $controller->sendLink($post('parent1@example.org', 'valid-token'))->getStatusCode());
    $this->assertSame(Response::HTTP_NO_CONTENT, $controller->sendLink($post('parent2@example.org', 'valid-token'))->getStatusCode());
  }

  #[Group('unit')]
  public function testSendLinkEnforcesPerIpDailyLimitAfterCaptcha(): void
  {
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->exactly(11))->method('sendManagementLink');

    $captcha_verifier = $this->createStub(CaptchaVerifier::class);
    $captcha_verifier->method('verify')->willReturnCallback(
      static fn (string $token): array => ['success' => 'valid-token' === $token]
    );

    $email_limiter_factory = new RateLimiterFactory(
      ['id' => 'parent_portal_daily', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '24 hours'],
      new InMemoryStorage(),
    );
    $ip_limiter_factory = new RateLimiterFactory(
      ['id' => 'parent_portal_ip_daily', 'policy' => 'sliding_window', 'limit' => 10, 'interval' => '24 hours'],
      new InMemoryStorage(),
    );

    $controller = new ParentPortalController(
      $consent_service,
      $this->createVerifyEmailHelper(),
      $this->createStub(UserRepository::class),
      $captcha_verifier,
      new NullLogger(),
      $email_limiter_factory,
      $ip_limiter_factory,
      $this->createStub(UserDataExporter::class),
      new JmsSerializer(),
      $this->createTranslator(),
    );

    $post = static function (string $email, string $token, string $ip = '198.51.100.10'): Request {
      $request = Request::create(
        '/parent/send-link',
        'POST',
        server: ['REMOTE_ADDR' => $ip],
        content: (string) json_encode(['email' => $email, 'captcha_token' => $token]),
      );
      $request->setSession(new Session(new MockArraySessionStorage()));

      return $request;
    };

    // Failed captcha must not consume the per-IP daily quota.
    $this->assertSame(Response::HTTP_FORBIDDEN, $controller->sendLink($post('parent0@example.org', 'bad-token'))->getStatusCode());

    for ($i = 1; $i <= 10; ++$i) {
      $this->assertSame(Response::HTTP_NO_CONTENT, $controller->sendLink($post('parent'.$i.'@example.org', 'valid-token'))->getStatusCode());
    }

    // The 11th distinct email from the same IP is blocked, while another IP still succeeds.
    $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $controller->sendLink($post('parent11@example.org', 'valid-token'))->getStatusCode());
    $this->assertSame(Response::HTTP_NO_CONTENT, $controller->sendLink($post('parent11@example.org', 'valid-token', '198.51.100.20'))->getStatusCode());
  }

  #[Group('unit')]
  public function testAFlashMessageIsTranslatedWithTheUsername(): void
  {
    $request = $this->createRequest('/parent/delete', 'POST');
    $this->verifyParent($request, 'parent@example.org', time() + 3600);
    $flash_request = $this->createRequest('/');

    $this->createController(null, null, $this->createChild('parent@example.org'), true, null, $flash_request)
      ->deleteAccount($request, 'child-1')
    ;

    /** @var Session $session */
    $session = $flash_request->getSession();
    $this->assertSame(['catroweb:parent.flash.accountDeleted Child'], $session->getFlashBag()->get('success'));
  }

  #[Group('unit')]
  public function testAnInvalidEmailIsAnsweredWithATranslatedMessage(): void
  {
    $request = Request::create('/parent/send-link', 'POST', content: '{"email":"nope"}');

    $response = $this->createController()->sendLink($request);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    $this->assertSame(['email' => 'catroweb:parent.flash.invalidEmail'], json_decode((string) $response->getContent(), true));
  }

  private function createTranslator(): TranslatorInterface
  {
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnCallback(
      static fn (string $id, array $parameters, string $domain): string => trim($domain.':'.$id.' '.implode(' ', $parameters))
    );

    return $translator;
  }

  private function createRequest(string $uri, string $method = 'GET'): Request
  {
    $request = Request::create($uri, $method);
    $request->setSession(new Session(new MockArraySessionStorage()));

    return $request;
  }

  private function createChild(?string $parent_email): User
  {
    $child = $this->createStub(User::class);
    $child->method('getParentEmail')->willReturn($parent_email);
    $child->method('getUsername')->willReturn('Child');
    $child->method('isMinor')->willReturn(true);

    return $child;
  }

  private function createController(
    ?ParentalConsentService $consent_service = null,
    ?VerifyEmailHelperInterface $verify_email_helper = null,
    ?User $child = null,
    bool $csrf_valid = true,
    ?UserDataExporter $data_exporter = null,
    ?Request $flash_request = null,
  ): ParentPortalController {
    $consent_service ??= $this->createStub(ParentalConsentService::class);
    if (!$data_exporter instanceof UserDataExporter) {
      $data_exporter = $this->createStub(UserDataExporter::class);
      $data_exporter->method('export')->willReturn(new UserDataExportResponse(['profile' => new UserDataExportResponseProfile()]));
    }
    $user_repository = $this->createStub(UserRepository::class);
    $user_repository->method('find')->willReturn($child);

    $controller = new ParentPortalController(
      $consent_service,
      $verify_email_helper ?? $this->createVerifyEmailHelper(),
      $user_repository,
      $this->createStub(CaptchaVerifier::class),
      new NullLogger(),
      $this->createStub(RateLimiterFactoryInterface::class),
      $this->createStub(RateLimiterFactoryInterface::class),
      $data_exporter,
      new JmsSerializer(),
      $this->createTranslator(),
    );

    $csrf = $this->createStub(CsrfTokenManagerInterface::class);
    $csrf->method('isTokenValid')->willReturn($csrf_valid);
    $router = $this->createStub(UrlGeneratorInterface::class);
    $router->method('generate')->willReturn('/app/parent');
    $twig = $this->createStub(Environment::class);
    $twig->method('render')->willReturn('page');

    $request_stack = new RequestStack();
    $request_stack->push($flash_request ?? $this->createRequest('/'));

    $container = new Container();
    $container->set('security.csrf.token_manager', $csrf);
    $container->set('router', $router);
    $container->set('twig', $twig);
    $container->set('request_stack', $request_stack);
    $controller->setContainer($container);

    return $controller;
  }
}
