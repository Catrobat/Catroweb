<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Controller\Security;

use App\Application\Controller\Security\RegistrationController;
use App\DB\Entity\User\User;
use App\Security\Authentication\VerifyEmail;
use App\Security\ParentalConsent\ParentalConsentService;
use App\User\Achievements\AchievementManager;
use Doctrine\ORM\EntityManagerInterface;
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
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use SymfonyCasts\Bundle\VerifyEmail\Model\VerifyEmailSignatureComponents;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * @internal
 */
#[CoversClass(RegistrationController::class)]
final class RegistrationControllerTest extends TestCase
{
  #[Group('unit')]
  public function testVerificationSendsOneConsentRequestPerAccountAndDay(): void
  {
    $children = ['child-1' => $this->createChild('child-1'), 'child-2' => $this->createChild('child-2')];
    $entity_manager = $this->createStub(EntityManagerInterface::class);
    $entity_manager->method('find')->willReturnCallback(static fn (string $class, string $id): User => $children[$id]);
    $asked = [];
    $consent_service = $this->createStub(ParentalConsentService::class);
    $consent_service->method('sendConsentRequest')->willReturnCallback(static function (User $user) use (&$asked): bool {
      $asked[] = $user->getId();

      return true;
    });

    $controller = new RegistrationController(
      $this->createVerifyEmailHelper(),
      $entity_manager,
      new NullLogger(),
      $this->createStub(AchievementManager::class),
      $this->createStub(VerifyEmail::class),
      $consent_service,
      new RateLimiterFactory(['id' => 'test', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '24 hours'], new InMemoryStorage()),
    );
    $router = $this->createStub(UrlGeneratorInterface::class);
    $router->method('generate')->willReturn('/app/');
    $container = new Container();
    $container->set('router', $router);
    $controller->setContainer($container);

    foreach (['child-1', 'child-1', 'child-2'] as $id) {
      $this->assertSame(302, $controller->verifyUserEmail(Request::create('/app/verify?id='.$id))->getStatusCode());
    }

    $this->assertSame(['child-1', 'child-2'], $asked);
    $this->assertTrue($children['child-1']->isVerified());
  }

  #[Group('unit')]
  public function testChangeParentEmailDoesNotConsumeQuotaOnInvalidOrOwnEmail(): void
  {
    $child = $this->createChild('child-1');
    $entity_manager = $this->createStub(EntityManagerInterface::class);
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->exactly(2))->method('sendConsentRequest')->with($child)->willReturn(false);

    $controller = new RegistrationController(
      $this->createVerifyEmailHelper(),
      $entity_manager,
      new NullLogger(),
      $this->createStub(AchievementManager::class),
      $this->createStub(VerifyEmail::class),
      $consent_service,
      new RateLimiterFactory(['id' => 'test', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '24 hours'], new InMemoryStorage()),
    );

    $request_stack = $this->signIn($controller, $child);

    $submit = static function (string $parent_email) use ($request_stack): Request {
      $request = Request::create('/app/consent-pending/change-email', 'POST', [
        '_csrf_token' => 'token',
        'parent_email' => $parent_email,
      ]);
      $request->setSession(new Session(new MockArraySessionStorage()));
      $request_stack->push($request);

      return $request;
    };

    // Invalid email, own email, and current parent email must not consume the daily quota.
    $this->assertSame(Response::HTTP_FOUND, $controller->changeParentEmail($submit('not-an-email'))->getStatusCode());
    $this->assertSame(Response::HTTP_FOUND, $controller->changeParentEmail($submit('child-1@example.org'))->getStatusCode());
    $this->assertSame(Response::HTTP_FOUND, $controller->changeParentEmail($submit('parent@example.org'))->getStatusCode());

    // Valid new parent email still succeeds once, and a second change on the same day is blocked.
    $valid_request = $submit('new-parent@example.org');
    $this->assertSame(Response::HTTP_FOUND, $controller->changeParentEmail($valid_request)->getStatusCode());
    $this->assertSame('new-parent@example.org', $child->getParentEmail());
    $session = $valid_request->getSession();
    $this->assertInstanceOf(Session::class, $session);
    $this->assertSame(['Consent request could not be sent. Please try again later.'], $session->getFlashBag()->get('error'));
    $this->assertSame([], $session->getFlashBag()->get('success'));

    $blocked_request = $submit('another-parent@example.org');
    $this->assertSame(Response::HTTP_FOUND, $controller->changeParentEmail($blocked_request)->getStatusCode());
    $this->assertSame('new-parent@example.org', $child->getParentEmail());

    $resend_request = Request::create('/app/consent-pending/resend', 'POST', ['_csrf_token' => 'token']);
    $resend_request->setSession(new Session(new MockArraySessionStorage()));
    $request_stack->push($resend_request);
    $this->assertSame(Response::HTTP_FOUND, $controller->resendConsentEmail($resend_request)->getStatusCode());
    $session = $resend_request->getSession();
    $this->assertInstanceOf(Session::class, $session);
    $this->assertSame(['Consent email could not be sent. Please try again later.'], $session->getFlashBag()->get('error'));
    $this->assertSame([], $session->getFlashBag()->get('success'));
  }

  #[Group('unit')]
  public function testResendConsentEmailKeepsQuotaWhenTheMailCouldNotBeSent(): void
  {
    $child = $this->createChild('child-1');
    $consent_service = $this->createMock(ParentalConsentService::class);
    $consent_service->expects($this->exactly(2))->method('sendConsentRequest')->with($child)
      ->willReturnOnConsecutiveCalls(false, true)
    ;

    $controller = new RegistrationController(
      $this->createVerifyEmailHelper(),
      $this->createStub(EntityManagerInterface::class),
      new NullLogger(),
      $this->createStub(AchievementManager::class),
      $this->createStub(VerifyEmail::class),
      $consent_service,
      new RateLimiterFactory(['id' => 'test', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '24 hours'], new InMemoryStorage()),
    );
    $request_stack = $this->signIn($controller, $child);

    // Failed send, successful retry, then the daily limit applies.
    $expected_flashes = [
      ['error' => ['Consent email could not be sent. Please try again later.']],
      ['success' => ['Consent email resent to parent@example.org']],
      ['error' => ['You can only resend once per day. Please try again tomorrow.']],
    ];
    foreach ($expected_flashes as $expected) {
      $request = Request::create('/app/consent-pending/resend', 'POST', ['_csrf_token' => 'token']);
      $session = new Session(new MockArraySessionStorage());
      $request->setSession($session);
      $request_stack->push($request);

      $this->assertSame(Response::HTTP_FOUND, $controller->resendConsentEmail($request)->getStatusCode());
      $this->assertSame($expected, $session->getFlashBag()->all());
    }
  }

  private function signIn(RegistrationController $controller, User $user): RequestStack
  {
    $token = $this->createStub(TokenInterface::class);
    $token->method('getUser')->willReturn($user);
    $token_storage = $this->createStub(TokenStorageInterface::class);
    $token_storage->method('getToken')->willReturn($token);
    $csrf = $this->createStub(CsrfTokenManagerInterface::class);
    $csrf->method('isTokenValid')->willReturn(true);
    $router = $this->createStub(UrlGeneratorInterface::class);
    $router->method('generate')->willReturn('/app/consent-pending');

    $request_stack = new RequestStack();
    $container = new Container();
    $container->set('security.token_storage', $token_storage);
    $container->set('security.csrf.token_manager', $csrf);
    $container->set('router', $router);
    $container->set('request_stack', $request_stack);
    $controller->setContainer($container);

    return $request_stack;
  }

  /** The interface declares validateEmailConfirmationFromRequest() only as an annotation, so a stub does not have it. */
  private function createVerifyEmailHelper(): VerifyEmailHelperInterface
  {
    return new class implements VerifyEmailHelperInterface {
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
      }
    };
  }

  private function createChild(string $id): User
  {
    $child = new User();
    $child->setId($id);
    $child->setUsername($id);
    $child->setEmail($id.'@example.org');
    $child->setConsentStatus('pending');
    $child->setParentEmail('parent@example.org');

    return $child;
  }
}
