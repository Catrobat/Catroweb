<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Controller\Security;

use App\Application\Controller\Security\LoginController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Twig\Environment;

/**
 * @internal
 */
#[CoversClass(LoginController::class)]
final class LoginControllerTest extends TestCase
{
  #[Group('unit')]
  public function testLoginPassesLastAuthenticationErrorToTemplate(): void
  {
    $auth_error = new CustomUserMessageAccountStatusException('The sign-in provider has not verified this email address.');

    $auth_utils = $this->createMock(AuthenticationUtils::class);
    $auth_utils->expects($this->once())->method('getLastAuthenticationError')->willReturn($auth_error);

    $twig = $this->createMock(Environment::class);
    $twig->expects($this->once())
      ->method('render')
      ->with('Security/LoginPage.html.twig', ['error' => $auth_error])
      ->willReturn('<html></html>')
    ;

    $container = new Container();
    $container->set('twig', $twig);

    $controller = new LoginController();
    $controller->setContainer($container);

    $response = $controller->login($auth_utils);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
  }
}
