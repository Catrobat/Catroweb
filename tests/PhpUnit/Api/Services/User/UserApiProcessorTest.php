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
use Symfony\Component\HttpFoundation\RequestStack;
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

  public function testATooLongCurrentlyWorkingOnIsCutToTheColumnSize(): void
  {
    $user = $this->updateCurrentlyWorkingOn(str_repeat('a', 300));

    $this->assertSame(str_repeat('a', User::MAX_CURRENTLY_WORKING_ON_LENGTH), $user->getCurrentlyWorkingOn());
  }

  public function testACurrentlyWorkingOnThatGrowsThroughRedactionStillFits(): void
  {
    $user = $this->updateCurrentlyWorkingOn(str_repeat('a', 248).' x@y.io');

    $stored = (string) $user->getCurrentlyWorkingOn();
    $this->assertSame(User::MAX_CURRENTLY_WORKING_ON_LENGTH, mb_strlen($stored));
    $this->assertStringNotContainsString('x@y.io', $stored);
  }

  public function testAPhoneNumberCompletedByTheCutIsRedacted(): void
  {
    // "+43660123456789x" is no phone number, the cut leaves "+4366012345678" at the end
    $user = $this->updateCurrentlyWorkingOn(str_repeat('a', 240).' +43660123456789x');

    $stored = (string) $user->getCurrentlyWorkingOn();
    $this->assertLessThanOrEqual(User::MAX_CURRENTLY_WORKING_ON_LENGTH, mb_strlen($stored));
    $this->assertStringNotContainsString('+436601234', $stored);
    $this->assertStringStartsWith(str_repeat('a', 240).' [contact', $stored);
  }

  public function testAShortCurrentlyWorkingOnIsKept(): void
  {
    $user = $this->updateCurrentlyWorkingOn('A game about penguins 🐧');

    $this->assertSame('A game about penguins 🐧', $user->getCurrentlyWorkingOn());
  }

  private function updateCurrentlyWorkingOn(string $text): User
  {
    $user = new User();
    $user->setUsername('Catrobat');
    $user->setEmail('catrobat@example.com');

    $processor = new UserApiProcessor(
      $this->createStub(UserManager::class),
      new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $this->createStub(UserAvatarService::class),
      $this->createStub(AutoModerationService::class),
      $this->createStub(MailerAdapter::class),
      $this->createStub(TranslatorInterface::class),
    );

    $processor->updateUser($user, new UpdateUserRequest(['currently_working_on' => $text]));

    return $user;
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
