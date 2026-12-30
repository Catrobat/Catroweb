<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\User;

use App\Api\Services\User\UserApiProcessor;
use App\DB\Entity\User\User;
use App\DB\Enum\ContentType;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\System\Mail\MailerAdapter;
use App\User\ReindexUserProjects;
use App\User\UserAvatarService;
use App\User\UserManager;
use OpenAPI\Server\Model\UpdateUserRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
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

  public function testRenamingTheUserReindexesTheirProjects(): void
  {
    $bus = $this->createMock(MessageBusInterface::class);
    $bus->expects($this->once())
      ->method('dispatch')
      ->with($this->callback(static fn (object $message): bool => $message instanceof ReindexUserProjects && 'u1' === $message->user_id))
      ->willReturn(new Envelope(new \stdClass()))
    ;

    $this->updateUser($this->createStub(MailerAdapter::class), ['username' => 'Renamed'], bus: $bus);
  }

  public function testAnUpdateWithoutANewUsernameDoesNotReindexTheProjects(): void
  {
    $bus = $this->createMock(MessageBusInterface::class);
    $bus->expects($this->never())->method('dispatch');

    $this->updateUser($this->createStub(MailerAdapter::class), ['username' => 'Catrobat', 'about' => 'Hello'], bus: $bus);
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

  public function testAnAboutIsSanitized(): void
  {
    $sanitized = $this->createProcessor()->sanitizeAbout('Mail me at x@y.io');

    $this->assertStringNotContainsString('x@y.io', (string) $sanitized);
  }

  public function testAnAboutOverTwiceTheLimitIsNotSanitized(): void
  {
    $text_sanitizer = $this->createMock(TextSanitizer::class);
    $text_sanitizer->expects($this->never())->method('sanitize');
    $text = str_repeat('a', 2 * User::MAX_ABOUT_LENGTH + 1);

    $this->assertSame($text, $this->createProcessor($text_sanitizer)->sanitizeAbout($text));
  }

  public function testACurrentlyWorkingOnIsSanitized(): void
  {
    $sanitized = $this->createProcessor()->sanitizeCurrentlyWorkingOn('Mail me at x@y.io');

    $this->assertStringNotContainsString('x@y.io', (string) $sanitized);
  }

  public function testACurrentlyWorkingOnIsSanitizedBeforeItsLengthIsChecked(): void
  {
    // Redaction makes it longer than the column, so validation rejects it instead of the database.
    $sanitized = (string) $this->createProcessor()->sanitizeCurrentlyWorkingOn(str_repeat('a', 248).' x@y.io');

    $this->assertStringNotContainsString('x@y.io', $sanitized);
    $this->assertGreaterThan(User::MAX_CURRENTLY_WORKING_ON_LENGTH, mb_strlen($sanitized));
  }

  public function testACurrentlyWorkingOnOverTwiceTheLimitIsNotSanitized(): void
  {
    $text_sanitizer = $this->createMock(TextSanitizer::class);
    $text_sanitizer->expects($this->never())->method('sanitize');
    $text = str_repeat('a', 2 * User::MAX_CURRENTLY_WORKING_ON_LENGTH + 1);

    $this->assertSame($text, $this->createProcessor($text_sanitizer)->sanitizeCurrentlyWorkingOn($text));
  }

  public function testNoCurrentlyWorkingOnStaysNull(): void
  {
    $this->assertNull($this->createProcessor()->sanitizeCurrentlyWorkingOn(null));
  }

  public function testAPictureThatCouldNotBeScannedIsQueuedForAScan(): void
  {
    $auto_moderation = $this->createMock(AutoModerationService::class);
    $auto_moderation->expects($this->once())->method('queueImageScan')->with(ContentType::User, 'u1');
    $user = new User();
    $user->setId('u1');
    $processor = $this->createProcessor(auto_moderation: $auto_moderation);

    $processor->updateUser($user, new UpdateUserRequest(['picture' => 'data:image/png;base64,AAAA']), true);
    $processor->updateUser($user, new UpdateUserRequest(['picture' => 'data:image/png;base64,AAAA']));
  }

  public function testANewPictureIsStoredAsVariantsOnlyAndDropsTheLegacyColumn(): void
  {
    $user = new User();
    $user->setAvatar('data:image/png;base64,OLD');
    $avatar_service = $this->createMock(UserAvatarService::class);
    $avatar_service->expects($this->once())->method('storeFromDataUri')->with($user, 'data:image/png;base64,AAAA')->willReturn('key');
    $processor = $this->createProcessor(avatar_service: $avatar_service);

    $processor->updateUser($user, new UpdateUserRequest(['picture' => 'data:image/png;base64,AAAA']));

    $this->assertNull($user->getAvatar());
  }

  public function testAPictureThatCouldNotBeStoredKeepsTheLegacyColumn(): void
  {
    $user = new User();
    $user->setAvatar('data:image/png;base64,OLD');
    $avatar_service = $this->createStub(UserAvatarService::class);
    $avatar_service->method('storeFromDataUri')->willReturn(null);

    $this->createProcessor(avatar_service: $avatar_service)->updateUser($user, new UpdateUserRequest(['picture' => 'not-a-data-uri']));

    $this->assertSame('data:image/png;base64,OLD', $user->getAvatar());
  }

  private function createProcessor(?TextSanitizer $text_sanitizer = null, ?AutoModerationService $auto_moderation = null, ?UserAvatarService $avatar_service = null): UserApiProcessor
  {
    return new UserApiProcessor(
      $this->createStub(UserManager::class),
      $text_sanitizer ?? new TextSanitizer($this->createStub(RequestStack::class), dirname(__DIR__, 5).'/config/moderation/wordlists'),
      $avatar_service ?? $this->createStub(UserAvatarService::class),
      $auto_moderation ?? $this->createStub(AutoModerationService::class),
      $this->createStub(MailerAdapter::class),
      $this->createStub(TranslatorInterface::class),
      $this->createBus(),
    );
  }

  private function createBus(): MessageBusInterface
  {
    $bus = $this->createStub(MessageBusInterface::class);
    $bus->method('dispatch')->willReturn(new Envelope(new \stdClass()));

    return $bus;
  }

  private function updateUser(MailerAdapter $mailer, array $request_data, bool $verified = true, ?MessageBusInterface $bus = null): void
  {
    $user = new User();
    $user->setId('u1');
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
      $bus ?? $this->createBus(),
    );

    $processor->updateUser($user, new UpdateUserRequest($request_data));
  }
}
