<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Controller\Security;

use App\Application\Controller\Security\ParentalConsentController;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\UserRepository;
use App\Security\ParentalConsent\ParentalConsentService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\InvalidSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Model\VerifyEmailSignatureComponents;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * @internal
 */
#[CoversClass(ParentalConsentController::class)]
final class ParentalConsentControllerTest extends TestCase
{
  #[Group('unit')]
  public function testConfirmConsentRedirectsToHomeWithSnackbarWhenIdIsMissing(): void
  {
    $request = $this->createRequest('/consent/confirm');

    $response = $this->createController($request)->confirmConsent($request);

    $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
    $this->assertSame(['catroweb:parent.flash.invalidConsentLink'], $this->getSnackbarFlashes($request));
    $this->assertSame([], $this->getErrorFlashes($request));
  }

  #[Group('unit')]
  public function testConfirmConsentRedirectsToHomeWithSnackbarWhenUserIsNotFound(): void
  {
    $request = $this->createRequest('/consent/confirm?id=404');

    $user_repository = $this->createStub(UserRepository::class);
    $user_repository->method('find')->willReturn(null);

    $response = $this->createController($request, user_repository: $user_repository)->confirmConsent($request);

    $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
    $this->assertSame(['catroweb:parent.flash.userNotFound'], $this->getSnackbarFlashes($request));
    $this->assertSame([], $this->getErrorFlashes($request));
  }

  #[Group('unit')]
  public function testConfirmConsentRedirectsToHomeWithSnackbarWhenSignatureIsInvalid(): void
  {
    $request = $this->createRequest('/consent/confirm?id=42');

    $user = new User();
    $user->setId('42');
    $user->setParentEmail('parent@example.org');

    $user_repository = $this->createStub(UserRepository::class);
    $user_repository->method('find')->willReturn($user);

    $verify_email_helper = new class implements VerifyEmailHelperInterface {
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
        throw new InvalidSignatureException();
      }
    };

    $response = $this->createController($request, $verify_email_helper, $user_repository)->confirmConsent($request);

    $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
    $this->assertSame(['catroweb:parent.flash.consentLinkExpired'], $this->getSnackbarFlashes($request));
    $this->assertSame([], $this->getErrorFlashes($request));
  }

  private function createController(
    Request $request,
    ?VerifyEmailHelperInterface $verify_email_helper = null,
    ?UserRepository $user_repository = null,
  ): ParentalConsentController {
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnCallback(
      static fn (string $id, array $parameters, string $domain): string => trim($domain.':'.$id.' '.implode(' ', $parameters))
    );

    $controller = new ParentalConsentController(
      $verify_email_helper ?? $this->createStub(VerifyEmailHelperInterface::class),
      $this->createStub(ParentalConsentService::class),
      $user_repository ?? $this->createStub(UserRepository::class),
      new NullLogger(),
      $translator,
    );

    $router = $this->createStub(UrlGeneratorInterface::class);
    $router->method('generate')->willReturn('/');

    $request_stack = new RequestStack();
    $request_stack->push($request);

    $container = new Container();
    $container->set('router', $router);
    $container->set('request_stack', $request_stack);
    $controller->setContainer($container);

    return $controller;
  }

  private function createRequest(string $uri): Request
  {
    $request = Request::create($uri);
    $request->setSession(new Session(new MockArraySessionStorage()));

    return $request;
  }

  /**
   * @return array<array-key, mixed>
   */
  private function getSnackbarFlashes(Request $request): array
  {
    /** @var Session $session */
    $session = $request->getSession();

    return $session->getFlashBag()->get('snackbar');
  }

  /**
   * @return array<array-key, mixed>
   */
  private function getErrorFlashes(Request $request): array
  {
    /** @var Session $session */
    $session = $request->getSession();

    return $session->getFlashBag()->get('error');
  }
}
