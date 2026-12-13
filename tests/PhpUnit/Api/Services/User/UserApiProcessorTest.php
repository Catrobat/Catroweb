<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\User;

use App\Api\Services\User\UserApiProcessor;
use App\DB\Entity\User\User;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\System\Mail\MailerAdapter;
use App\User\UserAvatarService;
use App\User\UserManager;
use OpenAPI\Server\Model\UpdateUserRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(UserApiProcessor::class)]
class UserApiProcessorTest extends TestCase
{
  public function testChangingTheEmailNotifiesThePreviousAddress(): void
  {
    $mailer = $this->createMock(MailerAdapter::class);
    $mailer->expects($this->once())
      ->method('send')
      ->with('old@example.com', $this->anything(), $this->anything(), ['username' => 'Catrobat'], 'verification')
      ->willReturn(true)
    ;

    $this->updateUser($mailer, ['email' => 'new@example.com']);
  }

  public function testTheNoticeNamesTheUsernameTheOwnerKnows(): void
  {
    $mailer = $this->createMock(MailerAdapter::class);
    $mailer->expects($this->once())
      ->method('send')
      ->with('old@example.com', $this->anything(), $this->anything(), ['username' => 'Catrobat'], 'verification')
      ->willReturn(true)
    ;

    $this->updateUser($mailer, ['username' => 'Renamed', 'email' => 'new@example.com']);
  }

  public function testAnUpdateWithoutANewEmailSendsNoNotice(): void
  {
    $mailer = $this->createMock(MailerAdapter::class);
    $mailer->expects($this->never())->method('send');

    $this->updateUser($mailer, ['email' => 'old@example.com', 'about' => 'Hello']);
  }

  public function testANewSpellingOfTheSameEmailSendsNoNotice(): void
  {
    $mailer = $this->createMock(MailerAdapter::class);
    $mailer->expects($this->never())->method('send');

    $this->updateUser($mailer, ['email' => 'Old@Example.com']);
  }

  public function testAnAddressThatWasNeverVerifiedGetsNoNotice(): void
  {
    $mailer = $this->createMock(MailerAdapter::class);
    $mailer->expects($this->never())->method('send');

    $this->updateUser($mailer, ['email' => 'new@example.com'], false);
  }

  private function updateUser(MailerAdapter $mailer, array $request_data, bool $verified = true): void
  {
    $user = new User();
    $user->setUsername('Catrobat');
    $user->setEmail('old@example.com');
    $user->setVerified($verified);

    $processor = new UserApiProcessor(
      $this->createStub(UserManager::class),
      $this->createStub(TextSanitizer::class),
      $this->createStub(UserAvatarService::class),
      $this->createStub(AutoModerationService::class),
      $mailer,
      $this->createStub(TranslatorInterface::class),
    );

    $processor->updateUser($user, new UpdateUserRequest($request_data));
  }
}
