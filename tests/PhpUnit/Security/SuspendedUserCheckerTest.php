<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security;

use App\DB\Entity\User\User;
use App\Security\SuspendedUserChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @internal
 */
#[CoversClass(SuspendedUserChecker::class)]
final class SuspendedUserCheckerTest extends TestCase
{
  private SuspendedUserChecker $checker;

  private RequestStack $request_stack;

  #[\Override]
  protected function setUp(): void
  {
    $this->request_stack = new RequestStack();
    $this->checker = new SuspendedUserChecker($this->request_stack);
  }

  #[Group('unit')]
  public function testSuspendedUserBlockedOnApiLogin(): void
  {
    $request = Request::create('/api/authentication', 'POST');
    $this->request_stack->push($request);

    $user = $this->createStub(User::class);
    $user->method('isEnabled')->willReturn(true);
    $user->method('getProfileHidden')->willReturn(true);

    $this->expectException(CustomUserMessageAccountStatusException::class);
    $this->expectExceptionMessage(SuspendedUserChecker::MESSAGE_KEY);

    $this->checker->checkPostAuth($user);
  }

  #[Group('unit')]
  public function testSuspendedUserAllowedOnWebLogin(): void
  {
    $this->expectNotToPerformAssertions();

    $request = Request::create('/api/authentication', 'POST');
    $request->headers->set('X-Auth-Mode', 'cookie');
    $this->request_stack->push($request);

    $user = $this->createStub(User::class);
    $user->method('isEnabled')->willReturn(true);
    $user->method('getProfileHidden')->willReturn(true);

    $this->checker->checkPostAuth($user);
  }

  #[Group('unit')]
  #[TestWith(['/login/check-google', true])]
  #[TestWith(['/login/check-apple', true])]
  #[TestWith(['/app/user', true])]
  #[TestWith(['/api/authentication', false])]
  #[TestWith(['/api/authentication/oauth', false])]
  #[TestWith(['/%61pi/authentication', false])] // the firewall matches the decoded path
  public function testSuspendedUserMayUseTheWebButNotTheApps(string $path, bool $allowed): void
  {
    $this->request_stack->push(Request::create($path));

    $user = $this->createStub(User::class);
    $user->method('isEnabled')->willReturn(true);
    $user->method('getProfileHidden')->willReturn(true);

    if ($allowed) {
      $this->expectNotToPerformAssertions();
    } else {
      $this->expectException(CustomUserMessageAccountStatusException::class);
    }

    $this->checker->checkPostAuth($user);
  }

  #[Group('unit')]
  public function testDisabledUserCannotSignInWithAProvider(): void
  {
    $this->request_stack->push(Request::create('/login/check-google'));

    $this->expectException(DisabledException::class);

    $this->checker->checkPreAuth(new User());
  }

  #[Group('unit')]
  #[TestWith(['cookie'])]
  #[TestWith([null])]
  public function testDisabledUserCannotSignIn(?string $auth_mode): void
  {
    $request = Request::create('/api/authentication', 'POST');
    $request->headers->set('X-Auth-Mode', $auth_mode);
    $this->request_stack->push($request);

    $this->expectException(DisabledException::class);

    $this->checker->checkPreAuth(new User());
  }

  #[Group('unit')]
  public function testActiveUserPassesWithoutException(): void
  {
    $this->expectNotToPerformAssertions();

    $user = $this->createStub(User::class);
    $user->method('isEnabled')->willReturn(true);
    $user->method('getProfileHidden')->willReturn(false);

    $this->checker->checkPreAuth($user);
    $this->checker->checkPostAuth($user);
  }

  #[Group('unit')]
  public function testNonUserInterfaceImplementationPassesWithoutException(): void
  {
    $this->expectNotToPerformAssertions();

    $user = $this->createStub(UserInterface::class);

    $this->checker->checkPreAuth($user);
    $this->checker->checkPostAuth($user);
  }

  #[Group('unit')]
  public function testCheckPreAuthLeavesSuspendedUsersToCheckPostAuth(): void
  {
    $this->expectNotToPerformAssertions();

    $user = $this->createStub(User::class);
    $user->method('isEnabled')->willReturn(true);
    $user->method('getProfileHidden')->willReturn(true);

    $this->checker->checkPreAuth($user);
  }
}
