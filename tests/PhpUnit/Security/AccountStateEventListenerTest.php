<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security;

use App\DB\Entity\User\User;
use App\Security\AccountStateEventListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * @internal
 */
#[CoversClass(AccountStateEventListener::class)]
final class AccountStateEventListenerTest extends TestCase
{
  #[DataProvider('provideWrites')]
  public function testWritesOfASuspendedAccount(string $path, bool $refused): void
  {
    $user = new User();
    $user->setUsername('kid');
    $user->setDateOfBirth(new \DateTime('2000-01-01'));
    $user->setVerified(true);
    $user->setProfileHidden(true);

    $token_storage = new TokenStorage();
    $token_storage->setToken(new UsernamePasswordToken($user, 'api'));

    $event = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create($path, 'POST'), HttpKernelInterface::MAIN_REQUEST);
    new AccountStateEventListener($token_storage)($event);

    $this->assertSame($refused ? 403 : null, $event->getResponse()?->getStatusCode());
  }

  /**
   * @return iterable<string, array{string, bool}>
   */
  public static function provideWrites(): iterable
  {
    yield 'comment' => ['/api/projects/1/comments', true];
    yield 'appeal' => ['/api/projects/1/appeal', false];
  }
}
