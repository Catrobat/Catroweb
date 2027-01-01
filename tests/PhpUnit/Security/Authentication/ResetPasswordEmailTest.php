<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security\Authentication;

use App\DB\Entity\User\User;
use App\Security\Authentication\ResetPasswordEmail;
use App\System\Mail\MailerAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * @internal
 */
#[CoversClass(ResetPasswordEmail::class)]
final class ResetPasswordEmailTest extends TestCase
{
  #[DataProvider('provideDeliveryResults')]
  public function testOnlyKeepsTokensForQueuedMail(bool $sent, bool $throws): void
  {
    $user = new User();
    $user->setEmail('user@example.org');
    $token = new ResetPasswordToken('the-generated-token', new \DateTimeImmutable('+1 hour'), time());
    $helper = $this->createMock(ResetPasswordHelperInterface::class);
    $helper->expects($this->once())->method('generateResetToken')->with($user)->willReturn($token);
    $helper->expects($sent ? $this->never() : $this->once())->method('removeResetRequest')->with('the-generated-token');
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturn('Reset password');
    $mailer = $this->createMock(MailerAdapter::class);
    $failure = new \RuntimeException('Queue unavailable');
    $mailer->expects($this->once())->method('send')->with('user@example.org', 'Reset password', 'Security/ResetPassword/ResetPasswordEmail.html.twig', ['resetToken' => $token], 'reset')->willReturnCallback(static function () use ($sent, $throws, $failure): bool {
      if ($throws) {
        throw $failure;
      }

      return $sent;
    });

    $caught = null;
    try {
      new ResetPasswordEmail($helper, $mailer, $translator)->init($user, 'en')->send();
    } catch (\RuntimeException $exception) {
      $caught = $exception;
    }
    if ($sent) {
      $this->assertNull($caught);
    } else {
      $this->assertInstanceOf(\RuntimeException::class, $caught);
      if ($throws) {
        $this->assertSame($failure, $caught);
      } else {
        $this->assertSame('The password reset email could not be queued.', $caught->getMessage());
      }
    }
  }

  /** @return iterable<string, array{bool, bool}> */
  public static function provideDeliveryResults(): iterable
  {
    yield 'queued' => [true, false];
    yield 'refused' => [false, false];
    yield 'queue exception' => [false, true];
  }
}
