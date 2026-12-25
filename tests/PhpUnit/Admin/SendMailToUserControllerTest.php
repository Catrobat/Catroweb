<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Admin;

use App\Admin\UserCommunication\SendMailToUser\SendMailToUserController;
use App\DB\Entity\User\User;
use App\Security\Authentication\ResetPasswordEmail;
use App\Security\Authentication\VerifyEmail;
use App\Security\ParentalConsent\ParentalConsentService;
use App\System\Mail\MailerAdapter;
use App\User\UserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sonata\AdminBundle\Admin\AdminInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;
use Twig\Environment;

/**
 * @internal
 */
#[CoversClass(SendMailToUserController::class)]
#[Group('unit')]
final class SendMailToUserControllerTest extends TestCase
{
  public function testSendActionReturns503WhenBasicEmailFailsToSend(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getEmail')->willReturn('user@example.org');

    $userManager = $this->createStub(UserManager::class);
    $userManager->method('findUserByUsername')->willReturn($user);

    $mailer = $this->createMock(MailerAdapter::class);
    $mailer->expects($this->once())->method('send')->willReturn(false);

    $controller = $this->controller($mailer, $userManager);

    $request = new Request([], [
      'username' => 'alice',
      'template' => 'basic',
      'subject' => 'Hello',
      'title' => 'Title',
      'message' => 'Body',
      '_sonata_csrf_token' => 'token',
    ]);

    $response = $controller->sendAction($request);

    $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
    $this->assertStringContainsString('was not sent', (string) $response->getContent());
  }

  public function testParentMailActionsReportRefusedDelivery(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getParentEmail')->willReturn('parent@example.org');
    $userManager = $this->createStub(UserManager::class);
    $userManager->method('findUserByUsername')->willReturn($user);
    $consent = $this->createMock(ParentalConsentService::class);
    $consent->expects($this->once())->method('sendConsentRequest')->with($user)->willReturn(false);
    $consent->expects($this->once())->method('sendManagementLink')->with('parent@example.org')->willReturn(false);
    $controller = $this->controller($this->createStub(MailerAdapter::class), $userManager, null, null, $consent);

    foreach (['consent', 'management'] as $template) {
      $request = new Request([], ['username' => 'alice', 'template' => $template, '_sonata_csrf_token' => 'token']);
      $response = $controller->sendAction($request);
      $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
      $this->assertStringContainsString('was not sent', (string) $response->getContent());
    }
  }

  public function testSendActionReturns503WhenResetEmailCannotBeQueued(): void
  {
    $user = $this->createStub(User::class);
    $userManager = $this->createStub(UserManager::class);
    $userManager->method('findUserByUsername')->willReturn($user);
    $resetEmail = $this->createMock(ResetPasswordEmail::class);
    $resetEmail->expects($this->once())->method('init')->with($user, '')->willReturnSelf();
    $resetEmail->expects($this->once())->method('send')->willThrowException(new \RuntimeException('Queue unavailable'));

    $controller = $this->controller($this->createStub(MailerAdapter::class), $userManager, null, $resetEmail);
    $response = $controller->sendAction(new Request([], [
      'username' => 'alice',
      'template' => 'reset',
      '_sonata_csrf_token' => 'token',
    ]));

    $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
    $this->assertSame('Reset password email was not sent', $response->getContent());
  }

  public function testRenderBasicEmailPassesOriginalMessageWithoutBrTags(): void
  {
    $user = $this->createStub(User::class);
    $userManager = $this->createStub(UserManager::class);
    $userManager->method('findUserByUsername')->willReturn($user);

    $longMessage = str_repeat('word ', 20)."\nnext line";
    $twig = $this->createMock(Environment::class);
    $twig->expects($this->once())
      ->method('render')
      ->with(
        'Admin/UserCommunication/SendMail/SimpleMessage.html.twig',
        [
          'message' => $longMessage,
          'subject' => 'Hello',
          'title' => 'Title',
        ]
      )
      ->willReturn('<p>ok</p>')
    ;

    $controller = $this->controller($this->createStub(MailerAdapter::class), $userManager, $twig);

    $request = new Request([
      'username' => 'alice',
      'subject' => 'Hello',
      'title' => 'Title',
      'message' => $longMessage,
    ]);

    $response = $controller->renderBasicEmail($request);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertSame('<p>ok</p>', $response->getContent());
  }

  private function controller(
    MailerAdapter $mailer,
    UserManager $userManager,
    ?Environment $twig = null,
    ?ResetPasswordEmail $resetEmail = null,
    ?ParentalConsentService $consent = null,
  ): SendMailToUserController {
    $controller = new SendMailToUserController(
      $mailer,
      $userManager,
      new NullLogger(),
      $this->createStub(VerifyEmailHelperInterface::class),
      $this->createStub(ParameterBagInterface::class),
      $this->createStub(VerifyEmail::class),
      $resetEmail ?? $this->createStub(ResetPasswordEmail::class),
      $consent ?? $this->createStub(ParentalConsentService::class),
    );

    $admin = $this->createStub(AdminInterface::class);
    new \ReflectionProperty($controller, 'admin')->setValue($controller, $admin);

    $csrf = $this->createStub(CsrfTokenManagerInterface::class);
    $csrf->method('isTokenValid')->willReturn(true);

    $container = new Container();
    $container->set('security.csrf.token_manager', $csrf);
    if (null !== $twig) {
      $container->set('twig', $twig);
    }
    $controller->setContainer($container);

    return $controller;
  }
}
