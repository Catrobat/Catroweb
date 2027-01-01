<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Authentication;

use App\Api\Services\Authentication\AuthenticationApiProcessor;
use App\Api\Services\AuthenticationManager;
use App\DB\Entity\User\User;
use App\User\Achievements\AchievementManager;
use App\User\UserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

/**
 * @internal
 */
#[CoversClass(AuthenticationApiProcessor::class)]
class AuthenticationApiProcessorTest extends TestCase
{
  /**
   * @param array<string, mixed> $payload
   */
  #[DataProvider('incompletePayloads')]
  public function testRefusesTokensWithoutUserIdOrEmailBeforeLookingUpAnyAccount(array $payload): void
  {
    $user_manager = $this->createMock(UserManager::class);
    $user_manager->expects($this->never())->method('findOneBy');
    $user_manager->expects($this->never())->method('findUserByEmail');

    $this->expectException(\RuntimeException::class);
    $this->processor($user_manager)->connectUserToAccount($payload, 'apple');
  }

  /**
   * @return array<string, array{array<string, mixed>}>
   */
  public static function incompletePayloads(): array
  {
    return [
      'no id' => [['id' => null, 'email' => 'someone@example.com']],
      'empty id' => [['id' => '', 'email' => 'someone@example.com']],
      'no email' => [['id' => '001234.abcd', 'email' => null]],
    ];
  }

  public function testClaimsTheAccountMatchedByEmailBeforeLinkingIt(): void
  {
    $existing = new User();
    $existing->setEnabled(true);
    $user_manager = $this->userManagerFindingByEmail($existing);
    $user_manager->expects($this->once())->method('claimUnverifiedAccountForOAuth')->with($existing);
    $user_manager->expects($this->once())->method('updateUser')->with($existing);

    $payload = ['id' => '001234.abcd', 'email' => 'someone@example.com', 'email_verified' => 'true'];

    $this->assertSame($existing, $this->processor($user_manager)->connectUserToAccount($payload, 'apple'));
    $this->assertSame('001234.abcd', $existing->getAppleId());
  }

  public function testRefusesToLinkWhenTheAccountCannotBeClaimed(): void
  {
    $existing = new User();
    $existing->setEnabled(true);
    $user_manager = $this->userManagerFindingByEmail($existing);
    $user_manager->expects($this->once())->method('claimUnverifiedAccountForOAuth')->with($existing)
      ->willThrowException(new CustomUserMessageAccountStatusException('consent revoked'))
    ;
    $user_manager->expects($this->never())->method('updateUser');

    try {
      $this->processor($user_manager)->connectUserToAccount(['id' => '001234.abcd', 'email' => 'someone@example.com', 'email_verified' => true], 'apple');
      $this->fail('linking must be refused');
    } catch (HttpException $e) {
      $this->assertSame(401, $e->getStatusCode());
    }

    $this->assertNull($existing->getAppleId());
  }

  #[DataProvider('refusedAccounts')]
  public function testDoesNotLinkASuspendedOrDisabledAccount(bool $enabled, bool $suspended): void
  {
    $existing = new User();
    $existing->setEnabled($enabled);
    $existing->setProfileHidden($suspended);
    $user_manager = $this->userManagerFindingByEmail($existing);
    $user_manager->expects($this->never())->method('claimUnverifiedAccountForOAuth');
    $user_manager->expects($this->never())->method('updateUser');

    $payload = ['id' => '001234.abcd', 'email' => 'someone@example.com', 'email_verified' => true];

    $this->assertSame($existing, $this->processor($user_manager)->connectUserToAccount($payload, 'apple'));
    $this->assertNull($existing->getAppleId());
  }

  /**
   * @return array<string, array{bool, bool}>
   */
  public static function refusedAccounts(): array
  {
    return ['suspended' => [true, true], 'disabled' => [false, false]];
  }

  /**
   * @param array<string, mixed> $payload
   */
  #[DataProvider('payloadsWithoutVerifiedEmail')]
  public function testRefusesToLinkOrCreateAnAccountWhenTheProviderDidNotVerifyTheEmail(array $payload): void
  {
    $user_manager = $this->createMock(UserManager::class);
    $user_manager->method('findOneBy')->willReturn(null);
    $user_manager->expects($this->never())->method('findUserByEmail');
    $user_manager->expects($this->never())->method('create');
    $user_manager->expects($this->never())->method('updateUser');

    try {
      $this->processor($user_manager)->connectUserToAccount($payload, 'google');
      $this->fail('an unverified email must not link or create an account');
    } catch (HttpException $e) {
      $this->assertSame(401, $e->getStatusCode());
    }
  }

  /**
   * @return array<string, array{array<string, mixed>}>
   */
  public static function payloadsWithoutVerifiedEmail(): array
  {
    return [
      'claim missing' => [['id' => 'g-1', 'email' => 'someone@example.com']],
      'false' => [['id' => 'g-1', 'email' => 'someone@example.com', 'email_verified' => false]],
      'string false' => [['id' => 'g-1', 'email' => 'someone@example.com', 'email_verified' => 'false']],
    ];
  }

  public function testTheEmailOfADeletedSuspendedAccountCreatesNoAccount(): void
  {
    $user_manager = $this->createMock(UserManager::class);
    $user_manager->method('findOneBy')->willReturn(null);
    $user_manager->method('findUserByEmail')->willReturn(null);
    $user_manager->method('isEmailSuspended')->willReturn(true);
    $user_manager->expects($this->never())->method('updateUser');

    $this->expectExceptionObject(new HttpException(401, 'Account suspended.'));

    $this->processor($user_manager)->connectUserToAccount(['id' => 'g-1', 'email' => 'banned@example.com', 'email_verified' => true], 'google');
  }

  #[DataProvider('providers')]
  public function testANewAccountIsSavedBeforeItsVerificationAchievementIsUnlocked(string $provider): void
  {
    $user = new User();
    $user_manager = $this->createMock(UserManager::class);
    $user_manager->method('findOneBy')->willReturn(null);
    $user_manager->method('findUserByEmail')->willReturn(null);
    $user_manager->method('findUserByUsername')->willReturn(null);
    $user_manager->method('isEmailSuspended')->willReturn(false);
    $user_manager->method('create')->willReturn($user);
    $user_manager->expects($this->once())->method('updateUser')->with($user)
      ->willReturnCallback(static function (User $user): void { $user->setId('saved-id'); })
    ;
    $achievement_manager = $this->createMock(AchievementManager::class);
    $achievement_manager->expects($this->once())->method('unlockAchievementAccountVerification')
      ->with($this->callback(static fn (User $user): bool => 'saved-id' === $user->getId()))
    ;

    $payload = ['id' => 'id-1', 'email' => 'someone@example.com', 'email_verified' => true];

    $this->assertSame($user, $this->processor($user_manager, $achievement_manager)->connectUserToAccount($payload, $provider));
    $this->assertTrue($user->isVerified());
  }

  /**
   * @return array<string, array{string}>
   */
  public static function providers(): array
  {
    return ['google' => ['google'], 'apple' => ['apple']];
  }

  #[DataProvider('displayNames')]
  public function testTheUsernameOfANewAccountFollowsTheRegistrationRules(string $name, string $expected): void
  {
    $user = new User();
    $user_manager = $this->createStub(UserManager::class);
    $user_manager->method('create')->willReturn($user);

    $payload = ['id' => 'g-1', 'email' => 'someone@example.com', 'email_verified' => true, 'name' => $name];
    $this->processor($user_manager)->connectUserToAccount($payload, 'google');

    $this->assertSame($expected, $user->getUsername());
  }

  /**
   * @return array<string, array{string, string}>
   */
  public static function displayNames(): array
  {
    return [
      'usable name' => ['Jane Doe', 'JaneDoe'],
      'too short' => ['Al', 'user'],
      'too long' => [str_repeat('a', 181), 'user'],
      'invisible character' => ["admin\u{200B}", 'user'],
      'scratch prefix' => ['Scratch: admin', 'user'],
    ];
  }

  private function userManagerFindingByEmail(User $user): UserManager&MockObject
  {
    $user_manager = $this->createMock(UserManager::class);
    $user_manager->method('findOneBy')->willReturn(null);
    $user_manager->method('findUserByEmail')->willReturn($user);

    return $user_manager;
  }

  private function processor(UserManager $user_manager, ?AchievementManager $achievement_manager = null): AuthenticationApiProcessor
  {
    return new AuthenticationApiProcessor($user_manager, $this->createStub(AuthenticationManager::class), $achievement_manager ?? $this->createStub(AchievementManager::class));
  }
}
