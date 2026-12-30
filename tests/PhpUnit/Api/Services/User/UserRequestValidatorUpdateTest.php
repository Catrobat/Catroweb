<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\User;

use App\Api\Services\User\UserRequestValidator;
use App\DB\Entity\User\User;
use App\Moderation\LinkDetector;
use App\Security\ContentSafety\ContentSafetyResult;
use App\Security\ContentSafety\ContentSafetyScanner;
use App\User\UserManager;
use OpenAPI\Server\Model\RegisterRequest;
use OpenAPI\Server\Model\UpdateUserRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The user manager finds usernames and emails regardless of case, so each test passes the account it finds.
 *
 * @internal
 */
#[CoversClass(UserRequestValidator::class)]
class UserRequestValidatorUpdateTest extends TestCase
{
  private User $user;

  #[\Override]
  protected function setUp(): void
  {
    $this->user = $this->createUser('1', 'Catrobat', 'catrobat@example.com');
  }

  public function testChangingOnlyTheCaseOfTheOwnUsernameIsAllowed(): void
  {
    $errors = $this->validateUpdate(['username' => 'CATROBAT'], $this->user);

    $this->assertSame([], $errors);
  }

  public function testTheUsernameOfAnotherUserIsAlreadyInUse(): void
  {
    $other_user = $this->createUser('2', 'Catroweb', 'catroweb@example.com');

    $errors = $this->validateUpdate(['username' => 'catroweb'], $other_user);

    $this->assertSame(['username' => 'api.registerUser.usernameAlreadyInUse'], $errors);
  }

  public function testChangingOnlyTheCaseOfTheOwnEmailIsAllowed(): void
  {
    $errors = $this->validateUpdate(['email' => 'Catrobat@Example.com'], $this->user);

    $this->assertSame([], $errors);
  }

  public function testTheEmailOfAnotherUserIsAlreadyInUse(): void
  {
    $other_user = $this->createUser('2', 'Catroweb', 'catroweb@example.com');

    $errors = $this->validateUpdate(['email' => 'Catroweb@example.com', 'current_password' => '123456'], $other_user, true);

    $this->assertSame(['email' => 'api.registerUser.emailAlreadyInUse'], $errors);
  }

  public function testTheEmailOfADeletedSuspendedAccountLooksTaken(): void
  {
    $errors = $this->validateUpdate(['email' => 'banned@example.com', 'current_password' => '123456'], null, true);

    $this->assertSame(['email' => 'api.registerUser.emailAlreadyInUse'], $errors);
  }

  public function testChangingTheEmailNeedsTheCurrentPassword(): void
  {
    $errors = $this->validateUpdate(['email' => 'new@example.com'], null);

    $this->assertSame(['current_password' => 'api.updateUser.currentPasswordMissing'], $errors);
  }

  public function testChangingTheEmailWithAWrongCurrentPasswordIsRejected(): void
  {
    $errors = $this->validateUpdate(['email' => 'new@example.com', 'current_password' => 'wrong'], null, false);

    $this->assertSame(['current_password' => 'api.updateUser.currentPasswordWrong'], $errors);
  }

  public function testChangingTheEmailWithTheCurrentPasswordIsAllowed(): void
  {
    $errors = $this->validateUpdate(['email' => 'new@example.com', 'current_password' => '123456'], null, true);

    $this->assertSame([], $errors);
  }

  #[DataProvider('provideSpellingsOfTheParentEmail')]
  public function testTheEmailMustDifferFromTheParentEmail(string $email): void
  {
    $this->user->setParentEmail('Parent@example.com');

    $errors = $this->validateUpdate(['email' => $email, 'current_password' => '123456'], null, true);

    $this->assertSame(['email' => 'api.registerUser.parentEmailSameAsUser'], $errors);
  }

  public static function provideSpellingsOfTheParentEmail(): \Generator
  {
    yield 'same' => ['Parent@example.com'];
    yield 'other case' => ['parent@EXAMPLE.com'];
    yield 'leading space' => [' parent@example.com'];
  }

  public function testAChildCanChangeToAnyOtherEmail(): void
  {
    $this->user->setParentEmail('parent@example.com');

    $this->assertSame([], $this->validateUpdate(['email' => 'new@example.com', 'current_password' => '123456'], null, true));
  }

  public function testAnAccountWithOnlyAnOAuthSignInChangesTheEmailWithoutAPassword(): void
  {
    $this->user->setOauthUser(true);

    $errors = $this->validateUpdate(['email' => 'new@example.com'], null);

    $this->assertSame([], $errors);
  }

  public function testAnOAuthAccountThatSetItsOwnPasswordNeedsItToChangeTheEmail(): void
  {
    $this->user->setOauthUser(true);
    $this->user->setOauthPasswordCreated(true);

    $errors = $this->validateUpdate(['email' => 'new@example.com'], null);

    $this->assertSame(['current_password' => 'api.updateUser.currentPasswordMissing'], $errors);
  }

  public function testAUsernameAtTheMaximumIsCountedInCharacters(): void
  {
    $errors = $this->validateUpdate(['username' => str_repeat('я', 180)], null);

    $this->assertSame([], $errors);
  }

  public function testAUsernameOverTheMaximumIsTooLong(): void
  {
    $errors = $this->validateUpdate(['username' => str_repeat('я', 181)], null);

    $this->assertSame(['username' => 'api.registerUser.usernameTooLong'], $errors);
  }

  public function testAUsernameWhoseLowercaseFormIsOverTheMaximumIsTooLong(): void
  {
    // Lowercase İ is i plus a combining dot: 180 characters become 360 in the canonical column.
    $errors = $this->validateUpdate(['username' => str_repeat('İ', 180)], null);

    $this->assertSame(['username' => 'api.registerUser.usernameTooLong'], $errors);
  }

  public function testAUsernameUnderTheMinimumIsTooShortEvenWithMultiByteCharacters(): void
  {
    $errors = $this->validateUpdate(['username' => '李明'], null);

    $this->assertSame(['username' => 'api.registerUser.usernameTooShort'], $errors);
  }

  public function testACurrentlyWorkingOnAsLongAsTheColumnIsAllowed(): void
  {
    $errors = $this->validateUpdate(['currently_working_on' => str_repeat('a', User::MAX_CURRENTLY_WORKING_ON_LENGTH)], null);

    $this->assertSame([], $errors);
  }

  public function testACurrentlyWorkingOnLongerThanTheColumnIsTooLong(): void
  {
    $errors = $this->validateUpdate(['currently_working_on' => str_repeat('a', User::MAX_CURRENTLY_WORKING_ON_LENGTH + 1)], null);

    $this->assertSame(['currently_working_on' => 'api.registerUser.currentlyWorkingOnTooLong'], $errors);
  }

  public function testACurrentlyWorkingOnIsCountedLikeTheFormCountsIt(): void
  {
    // The profile form counts an emoji as two, like the browser does for maxlength.
    $errors = $this->validateUpdate(['currently_working_on' => str_repeat('🐧', 128)], null);

    $this->assertSame(['currently_working_on' => 'api.registerUser.currentlyWorkingOnTooLong'], $errors);
  }

  public function testAnAboutAtTheLimitIsAllowed(): void
  {
    $errors = $this->validateUpdate(['about' => str_repeat('a', User::MAX_ABOUT_LENGTH)], null);

    $this->assertSame([], $errors);
  }

  public function testAnAboutOverTheLimitIsTooLong(): void
  {
    $errors = $this->validateUpdate(['about' => str_repeat('a', User::MAX_ABOUT_LENGTH + 1)], null);

    $this->assertSame(['about' => 'api.registerUser.aboutTooLong'], $errors);
  }

  public function testAnAboutOverTheLimitIsTooLongOnRegistration(): void
  {
    $request = new RegisterRequest([
      'email' => 'new@example.com',
      'username' => 'Newcomer',
      'password' => '123456',
      'date_of_birth' => '2000-01-01',
      'about' => str_repeat('a', User::MAX_ABOUT_LENGTH + 1),
    ]);

    $errors = $this->createValidator(null, false)->validateRegistration($request, 'en')->getErrors();

    $this->assertSame(['about' => 'api.registerUser.aboutTooLong'], $errors);
  }

  public function testALongerAboutSavedBeforeTheLimitCanBeSentAgainUnchanged(): void
  {
    $stored = str_repeat("a\r\n", User::MAX_ABOUT_LENGTH);
    $this->user->setAbout($stored);

    // The profile form sends it along with every change, with the line breaks the text area uses.
    $errors = $this->validateUpdate(['about' => str_replace("\r\n", "\n", $stored)], null);

    $this->assertSame([], $errors);
  }

  public function testALongerAboutSavedBeforeTheLimitMustFitWhenItIsChanged(): void
  {
    $this->user->setAbout(str_repeat('a', User::MAX_ABOUT_LENGTH + 2));

    $errors = $this->validateUpdate(['about' => str_repeat('a', User::MAX_ABOUT_LENGTH + 1)], null);

    $this->assertSame(['about' => 'api.registerUser.aboutTooLong'], $errors);
  }

  public function testAnEmailAsLongAsTheColumnIsAllowed(): void
  {
    $errors = $this->validateUpdate(['email' => self::emailOfLength(180), 'current_password' => '123456'], null, true);

    $this->assertSame([], $errors);
  }

  public function testAnEmailLongerThanTheColumnIsInvalid(): void
  {
    $errors = $this->validateUpdate(['email' => self::emailOfLength(181), 'current_password' => '123456'], null, true);

    $this->assertSame(['email' => 'api.registerUser.emailInvalid'], $errors);
  }

  #[DataProvider('provideUsernamesThatLookLikeAnotherName')]
  public function testAUsernameThatLooksLikeAnotherNameIsInvalid(string $username): void
  {
    $errors = $this->validateUpdate(['username' => $username], null);

    $this->assertSame(['username' => 'api.registerUser.usernameInvalid'], $errors);
  }

  public static function provideUsernamesThatLookLikeAnotherName(): \Generator
  {
    yield 'leading space' => [' Catrobat'];
    yield 'trailing space' => ['Catrobat '];
    yield 'leading no-break space' => ["\u{00A0}Catrobat"];
    yield 'zero-width space' => ["Catro\u{200B}bat"];
    yield 'right-to-left override' => ["\u{202E}Catrobat"];
    yield 'zero-width non-joiner in a Latin name' => ["Catro\u{200C}bat"];
    yield 'zero-width joiner at the start' => ["\u{200D}كاتروبات"];
    yield 'two zero-width joiners' => ["👨\u{200D}\u{200D}👩"];
    yield 'zero-width non-joiner between Han characters' => ["猫\u{200C}猫猫"];
    yield 'zero-width joiner between Han characters' => ["猫\u{200D}猫猫"];
    yield 'zero-width non-joiner between Hiragana' => ["ねこ\u{200C}ねこ"];
    yield 'zero-width joiner between emoji and a letter' => ["🐱\u{200D}Catrobat"];
    yield 'tab' => ["Catro\tbat"];
    yield 'line break' => ["Catro\nbat"];
  }

  public function testAnExistingUsernameSentAgainUnchangedIsNotChecked(): void
  {
    $this->user->setUsername(' Catrobat');

    $errors = $this->validateUpdate(['username' => ' Catrobat'], $this->user);

    $this->assertSame([], $errors);
  }

  #[DataProvider('provideUsernamesWithVisibleCharacters')]
  public function testUsernamesWithSpacesInsideAndOtherScriptsAreStillAllowed(string $username): void
  {
    $errors = $this->validateUpdate(['username' => $username], null);

    $this->assertSame([], $errors);
  }

  public static function provideUsernamesWithVisibleCharacters(): \Generator
  {
    yield 'space inside' => ['Catrobat Fan'];
    yield 'Cyrillic' => ['Катробат'];
    yield 'Arabic' => ['كاتروبات'];
    yield 'emoji' => ['Catrobat 🐱'];
    yield 'Persian with a zero-width non-joiner' => ["می\u{200C}خواهم"];
    yield 'emoji joined with a zero-width joiner' => ["Family 👨\u{200D}👩\u{200D}👧"];
    yield 'Devanagari with a zero-width joiner' => ["क्\u{200D}ष"];
    yield 'Bengali with a zero-width non-joiner' => ["ক্\u{200C}ষ"];
    yield 'Arabic with a zero-width joiner' => ["كا\u{200D}تروبات"];
    yield 'emoji with a skin tone joined with a zero-width joiner' => ["Fan 👩🏽\u{200D}💻"];
  }

  #[DataProvider('providePictureScans')]
  #[RequiresPhpExtension('imagick')]
  public function testAPictureTheScannerCouldNotCheckIsMarkedForALaterScan(ContentSafetyResult $result, bool $pending): void
  {
    $image = new \Imagick();
    $image->newImage(2, 2, 'red', 'png');
    $scanner = $this->createStub(ContentSafetyScanner::class);
    $scanner->method('scanImageBlob')->willReturn($result);
    $validator = $this->createValidator(null, false, $scanner);

    $request = new UpdateUserRequest(['picture' => 'data:image/png;base64,'.base64_encode($image->getImageBlob())]);
    $this->assertSame([], $validator->validateUpdateRequest($this->user, $request, 'en')->getErrors());

    $this->assertStringStartsWith('data:', (string) $request->getPicture());
    $this->assertSame($pending, $validator->isPictureScanPending());
  }

  /** @return iterable<string, array{ContentSafetyResult, bool}> */
  public static function providePictureScans(): iterable
  {
    yield 'scanned' => [new ContentSafetyResult(safe: true, nsfwScore: 0.1), false];
    yield 'scanner disabled' => [ContentSafetyResult::skipped(), false];
    yield 'scanner down' => [ContentSafetyResult::unavailable(), true];
  }

  /** A valid address: a 64 character local part and labels of at most 63 characters. */
  private static function emailOfLength(int $length): string
  {
    $domain = '';
    $remaining = $length - strlen(str_repeat('a', 64).'@.com');
    while ($remaining > 61) {
      $domain .= str_repeat('b', 60).'.';
      $remaining -= 61;
    }

    return str_repeat('a', 64).'@'.$domain.str_repeat('c', $remaining).'.com';
  }

  private function validateUpdate(array $request_data, ?User $found_user, bool $password_correct = false): array
  {
    return $this->createValidator($found_user, $password_correct)->validateUpdateRequest($this->user, new UpdateUserRequest($request_data), 'en')->getErrors();
  }

  private function createValidator(?User $found_user, bool $password_correct, ?ContentSafetyScanner $scanner = null): UserRequestValidator
  {
    $symfony_validator = $this->createStub(ValidatorInterface::class);
    $symfony_validator->method('validate')->willReturn(new ConstraintViolationList());
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnCallback(fn (string $id): string => $id);
    $user_manager = $this->createStub(UserManager::class);
    $user_manager->method('findUserByUsername')->willReturn($found_user);
    $user_manager->method('findUserByEmail')->willReturn($found_user);
    $user_manager->method('isEmailSuspended')->willReturnCallback(static fn (string $email): bool => 'banned@example.com' === $email);
    $cache = $this->createStub(CacheInterface::class);
    $cache->method('get')->willReturn(['com' => true]);
    $password_hasher = $this->createStub(PasswordHasherInterface::class);
    $password_hasher->method('verify')->willReturn($password_correct);
    $password_hasher_factory = $this->createStub(PasswordHasherFactoryInterface::class);
    $password_hasher_factory->method('getPasswordHasher')->willReturn($password_hasher);

    return new UserRequestValidator(
      $symfony_validator,
      $translator,
      $user_manager,
      $password_hasher_factory,
      $cache,
      $this->createStub(LoggerInterface::class),
      $scanner ?? $this->createStub(ContentSafetyScanner::class),
      new LinkDetector(),
    );
  }

  private function createUser(string $id, string $username, string $email): User
  {
    $user = new User();
    $user->setId($id);
    $user->setUsername($username);
    $user->setEmail($email);
    $user->setPassword('hashed password');

    return $user;
  }
}
