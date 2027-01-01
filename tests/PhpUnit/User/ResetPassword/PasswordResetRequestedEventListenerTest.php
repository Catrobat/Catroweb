<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User\ResetPassword;

use App\DB\Entity\User\User;
use App\Security\Authentication\ResetPasswordEmail;
use App\User\ResetPassword\PasswordResetRequestedEvent;
use App\User\ResetPassword\PasswordResetRequestedEventListener;
use App\User\UserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Translation\Translator;

/**
 * @internal
 */
#[CoversClass(PasswordResetRequestedEventListener::class)]
final class PasswordResetRequestedEventListenerTest extends TestCase
{
  #[DataProvider('provideAccounts')]
  public function testCreatesTheMailAfterTheResponseIsSent(bool $exists): void
  {
    $log = new \ArrayObject();
    $request_stack = new RequestStack();
    $locale_switcher = new LocaleSwitcher('en', []);

    $user_manager = $this->createStub(UserManager::class);
    $user_manager->method('findUserByEmail')->willReturnCallback(static function () use ($log, $exists): ?User {
      $log[] = 'lookup';

      return $exists ? new User() : null;
    });
    $email = $this->createStub(ResetPasswordEmail::class);
    $email->method('init')->willReturnSelf();
    $email->method('send')->willReturnCallback(static function () use ($log, $request_stack, $locale_switcher): void {
      $log[] = 'mail '.$request_stack->getCurrentRequest()?->getLocale().' '.$locale_switcher->getLocale();
    });

    // Wired as the attributes say, so the test covers when each part runs.
    $listener = new PasswordResetRequestedEventListener($user_manager, new NullLogger(), $email, $request_stack, $locale_switcher);
    $dispatcher = new EventDispatcher();
    foreach (new \ReflectionClass($listener)->getAttributes(AsEventListener::class) as $attribute) {
      $dispatcher->addListener((string) $attribute->newInstance()->event, [$listener, (string) $attribute->newInstance()->method]);
    }

    $dispatcher->dispatch(new PasswordResetRequestedEvent('kid@example.org'));
    $this->assertCount(0, $log, 'Creates the mail after the response is sent.');

    $terminate = $this->terminateEvent('de');
    $dispatcher->dispatch($terminate, KernelEvents::TERMINATE);
    $dispatcher->dispatch($terminate, KernelEvents::TERMINATE);

    $this->assertSame($exists ? ['lookup', 'mail de de_DE'] : ['lookup'], $log->getArrayCopy());
    $this->assertNull($request_stack->getCurrentRequest());
    $this->assertSame('en', $locale_switcher->getLocale());
  }

  /**
   * @return iterable<string, array{bool}>
   */
  public static function provideAccounts(): iterable
  {
    yield 'account exists' => [true];
    yield 'no account' => [false];
  }

  #[DataProvider('provideLocales')]
  public function testTheMailUsesOneSupportedLocale(string $request_locale, string $expected): void
  {
    $locales = [];
    // The real translator refuses malformed locales.
    $translator = new Translator('en');
    $locale_switcher = new LocaleSwitcher('en', [$translator]);
    $user_manager = $this->createStub(UserManager::class);
    $user_manager->method('findUserByEmail')->willReturn(new User());
    $email = $this->createStub(ResetPasswordEmail::class);
    $email->method('init')->willReturnCallback(static function (User $user, string $locale) use (&$locales, $email): ResetPasswordEmail {
      $locales[] = $locale;

      return $email;
    });
    $email->method('send')->willReturnCallback(static function () use (&$locales, $translator): void {
      $locales[] = $translator->getLocale();
    });

    $listener = new PasswordResetRequestedEventListener($user_manager, new NullLogger(), $email, new RequestStack(), $locale_switcher);
    $listener->onPasswordResetRequested(new PasswordResetRequestedEvent('kid@example.org'));
    $listener->onTerminate($this->terminateEvent($request_locale));

    $this->assertSame([$expected, $expected], $locales);
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function provideLocales(): iterable
  {
    yield 'supported' => ['pt_PT', 'pt_PT'];
    yield 'wildcard' => ['*', 'en'];
    yield 'malformed' => ['<x y>', 'en'];
    yield 'header list' => ['de-DE,de;q=0.9,en;q=0.8', 'de_DE'];
  }

  public function testAFailureIsLoggedAndDoesNotReachOtherListeners(): void
  {
    $user_manager = $this->createStub(UserManager::class);
    $user_manager->method('findUserByEmail')->willThrowException(new \Error('broken'));
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error');
    $request_stack = new RequestStack();

    $listener = new PasswordResetRequestedEventListener($user_manager, $logger, $this->createStub(ResetPasswordEmail::class), $request_stack, new LocaleSwitcher('en', []));
    $listener->onPasswordResetRequested(new PasswordResetRequestedEvent('kid@example.org'));
    $listener->onTerminate($this->terminateEvent('en'));

    $this->assertNull($request_stack->getCurrentRequest());
  }

  private function terminateEvent(string $locale): TerminateEvent
  {
    $request = new Request();
    $request->setLocale($locale);

    return new TerminateEvent($this->createStub(HttpKernelInterface::class), $request, new Response());
  }
}
