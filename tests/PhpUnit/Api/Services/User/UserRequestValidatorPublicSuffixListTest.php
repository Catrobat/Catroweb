<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\User;

use App\Api\Services\User\UserRequestValidator;
use App\Moderation\LinkDetector;
use App\Security\ContentSafety\ContentSafetyScanner;
use App\User\UserManager;
use OpenAPI\Server\Model\ResetPasswordRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The top-level domain of an email is checked against the Public Suffix List. That list comes from another site, so
 * the check must not reject every address while the list cannot be loaded, and must not remember that failure for long.
 *
 * @internal
 */
#[CoversClass(UserRequestValidator::class)]
class UserRequestValidatorPublicSuffixListTest extends TestCase
{
  private const string LIST = "// ===BEGIN ICANN DOMAINS===\ncom\norg\n*.ck\n!www.ck\n";

  private MockClock $clock;

  private ArrayAdapter $cache;

  private int $fetch_count = 0;

  #[\Override]
  protected function setUp(): void
  {
    $this->clock = new MockClock();
    $this->cache = new ArrayAdapter(clock: $this->clock);
  }

  #[DataProvider('provideListsThatAreNotUsable')]
  public function testAnEmailIsAcceptedWhileTheListCannotBeLoaded(string|false $fetched): void
  {
    $errors = $this->validateResetPasswordEmail('user@example.xyz', [$fetched]);

    $this->assertSame([], $errors);
  }

  /**
   * @return iterable<string, array{string|false}>
   */
  public static function provideListsThatAreNotUsable(): iterable
  {
    yield 'download failed' => [false];
    yield 'empty file' => [''];
    yield 'only comments' => ["// nothing here\n\n"];
  }

  public function testAFailedLoadIsTriedAgainAfterAFewMinutes(): void
  {
    $fetched = [false, self::LIST];

    $this->assertSame([], $this->validateResetPasswordEmail('user@example.xyz', $fetched));
    $this->assertSame(1, $this->fetch_count);

    $this->clock->sleep(60);
    $this->assertSame([], $this->validateResetPasswordEmail('user@example.xyz', $fetched));
    $this->assertSame(1, $this->fetch_count, 'The failure is remembered for a few minutes, not fetched on every request.');

    $this->clock->sleep(300);
    $this->assertSame(
      ['email' => 'api.registerUser.emailInvalid'],
      $this->validateResetPasswordEmail('user@example.xyz', $fetched),
      'Once the list is back the check applies again.'
    );
    $this->assertSame(2, $this->fetch_count);
  }

  public function testALoadedListIsKeptForADay(): void
  {
    $fetched = [self::LIST, self::LIST];

    $this->assertSame([], $this->validateResetPasswordEmail('user@example.com', $fetched));

    $this->clock->sleep(86300);
    $this->assertSame([], $this->validateResetPasswordEmail('user@example.com', $fetched));
    $this->assertSame(1, $this->fetch_count);

    $this->clock->sleep(200);
    $this->assertSame([], $this->validateResetPasswordEmail('user@example.com', $fetched));
    $this->assertSame(2, $this->fetch_count);
  }

  public function testAnUnknownTopLevelDomainIsRejectedWhileTheListIsLoaded(): void
  {
    $fetched = [self::LIST];

    $this->assertSame(['email' => 'api.registerUser.emailInvalid'], $this->validateResetPasswordEmail('user@example.xyz', $fetched));
    $this->assertSame([], $this->validateResetPasswordEmail('user@example.org', $fetched));
    $this->assertSame(1, $this->fetch_count);
  }

  /**
   * @param list<string|false> $fetched the answers of the list download, one per attempt (the last one repeats)
   *
   * @return array<string, string>
   */
  private function validateResetPasswordEmail(string $email, array $fetched): array
  {
    $validator = $this->createStub(ValidatorInterface::class);
    $validator->method('validate')->willReturn(new ConstraintViolationList());
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnCallback(fn (string $id): string => $id);

    $attempt = &$this->fetch_count;
    $fetch = static function () use (&$attempt, $fetched): string|false {
      return $fetched[min($attempt++, count($fetched) - 1)];
    };

    $request_validator = new class($validator, $translator, $this->createStub(UserManager::class), $this->createStub(PasswordHasherFactoryInterface::class), $this->cache, $this->createStub(LoggerInterface::class), $this->createStub(ContentSafetyScanner::class), new LinkDetector(), $fetch) extends UserRequestValidator {
      public function __construct(
        ValidatorInterface $validator,
        TranslatorInterface $translator,
        UserManager $user_manager,
        PasswordHasherFactoryInterface $password_hasher_factory,
        ArrayAdapter $cache,
        LoggerInterface $logger,
        ContentSafetyScanner $content_safety_scanner,
        LinkDetector $link_detector,
        private readonly \Closure $fetch,
      ) {
        parent::__construct($validator, $translator, $user_manager, $password_hasher_factory, $cache, $logger, $content_safety_scanner, $link_detector);
      }

      #[\Override]
      protected function fetchPublicSuffixList(): string|false
      {
        return ($this->fetch)();
      }
    };

    return $request_validator->validateResetPasswordRequest(new ResetPasswordRequest(['email' => $email]), 'en')->getErrors();
  }
}
