<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Controller\Security;

use App\Application\Controller\Security\ParentPortalController;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\UserRepository;
use App\Security\Captcha\CaptchaVerifier;
use App\Security\ParentalConsent\ParentalConsentService;
use Doctrine\Common\Collections\ArrayCollection;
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
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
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
    $request = $this->createRequest('/parent/manage?email=Parent@Example.org');
    $consent_service = $this->createStub(ParentalConsentService::class);
    $consent_service->method('getChildrenByParentEmail')->willReturn([$this->createChild('Parent@Example.org')]);

    $before = time();
    $response = $this->createController($consent_service)->manage($request);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $verified = $request->getSession()->get(self::SESSION_KEY);
    $this->assertIsArray($verified);
    $this->assertSame('Parent@Example.org', $verified['email']);
    $this->assertGreaterThanOrEqual($before, $verified['verified_at']);
    $this->assertLessThanOrEqual(time(), $verified['verified_at']);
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
    $this->verifyParent($request, 'parent@example.org', time());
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
    $this->verifyParent($request, '', time());
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->never())->method('deleteChildAccount');
    $consent_service->expects($this->never())->method('logAction');

    $response = $this->createController($consent_service, null, $this->createChild(null))->{$action}($request, 'child-1');

    $this->assertDenied($response);
  }

  #[Group('unit')]
  #[DataProvider('actionProvider')]
  public function testAnActionAfterTheLinkLifetimeIsDenied(string $action): void
  {
    $request = $this->createRequest('/parent/'.$action, 'POST');
    $this->verifyParent($request, 'parent@example.org', time() - 86401);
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
    $this->verifyParent($request, 'parent@example.org', time());
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->never())->method('deleteChildAccount');

    $response = $this->createController($consent_service, null, $this->createChild('parent@example.org'), false)->deleteAccount($request, 'child-1');

    $this->assertDenied($response);
  }

  #[Group('unit')]
  public function testDeleteWithAMatchingEmailWorksIgnoringTheCase(): void
  {
    $request = $this->createRequest('/parent/delete', 'POST');
    $this->verifyParent($request, 'Parent@Example.org', time());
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
    $this->verifyParent($request, 'parent@example.org', time());
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->once())->method('revokeConsent')->with($child);
    $this->assertSame(Response::HTTP_OK, $this->createController($consent_service, null, $child)->revokeConsent($request, 'child-1')->getStatusCode());

    $request = $this->createRequest('/parent/grant', 'POST');
    $this->verifyParent($request, 'parent@example.org', time());
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->once())->method('confirmConsent')->with($child);
    $this->assertSame(Response::HTTP_OK, $this->createController($consent_service, null, $child)->grantConsent($request, 'child-1')->getStatusCode());

    $request = $this->createRequest('/parent/export', 'POST');
    $this->verifyParent($request, 'parent@example.org', time());
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->once())->method('logAction')->with($child, 'data_export_requested');
    $response = $this->createController($consent_service, null, $child)->requestExport($request, 'child-1');
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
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

  private function verifyParent(Request $request, string $email, int $verified_at): void
  {
    $request->getSession()->set(self::SESSION_KEY, ['email' => $email, 'verified_at' => $verified_at]);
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
    $child->method('getProjects')->willReturn(new ArrayCollection());

    return $child;
  }

  private function createController(
    ?ParentalConsentService $consent_service = null,
    ?VerifyEmailHelperInterface $verify_email_helper = null,
    ?User $child = null,
    bool $csrf_valid = true,
  ): ParentPortalController {
    $consent_service ??= $this->createStub(ParentalConsentService::class);
    $user_repository = $this->createStub(UserRepository::class);
    $user_repository->method('find')->willReturn($child);

    $controller = new ParentPortalController(
      $consent_service,
      $verify_email_helper ?? $this->createVerifyEmailHelper(),
      $user_repository,
      $this->createStub(CaptchaVerifier::class),
      new NullLogger(),
      $this->createStub(RateLimiterFactoryInterface::class),
    );

    $csrf = $this->createStub(CsrfTokenManagerInterface::class);
    $csrf->method('isTokenValid')->willReturn($csrf_valid);
    $router = $this->createStub(UrlGeneratorInterface::class);
    $router->method('generate')->willReturn('/app/parent');
    $twig = $this->createStub(Environment::class);
    $twig->method('render')->willReturn('page');

    $request_stack = new RequestStack();
    $request_stack->push($this->createRequest('/'));

    $container = new Container();
    $container->set('security.csrf.token_manager', $csrf);
    $container->set('router', $router);
    $container->set('twig', $twig);
    $container->set('request_stack', $request_stack);
    $controller->setContainer($container);

    return $controller;
  }
}
