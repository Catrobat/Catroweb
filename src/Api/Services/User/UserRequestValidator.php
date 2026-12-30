<?php

declare(strict_types=1);

namespace App\Api\Services\User;

use App\Api\Services\Base\AbstractRequestValidator;
use App\Api\Services\GeneralValidator;
use App\Api\Services\ValidationWrapper;
use App\DB\Entity\User\User;
use App\Moderation\LinkDetector;
use App\Security\ContentSafety\ContentSafetyScanner;
use App\User\UserManager;
use App\Utils\CanonicalFieldsUpdater;
use OpenAPI\Server\Model\RegisterRequest;
use OpenAPI\Server\Model\ResetPasswordRequest;
use OpenAPI\Server\Model\UpdateUserRequest;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class UserRequestValidator extends AbstractRequestValidator
{
  public const int MIN_PASSWORD_LENGTH = 6;

  public const int MAX_PASSWORD_LENGTH = 4096;

  public const int MINIMUM_AGE = 3;

  public const int PARENTAL_CONSENT_AGE = 14;

  /** Users younger than this are flagged as minors. */
  public const int MINOR_AGE = 14;

  public const int MIN_USERNAME_LENGTH = 3;

  public const int MAX_USERNAME_LENGTH = 180;

  // The size of the email and email_canonical columns.
  public const int MAX_EMAIL_LENGTH = 180;

  // The longest address SMTP can deliver to (RFC 5321); the parent_email column holds 255.
  public const int MAX_PARENT_EMAIL_LENGTH = 254;

  public const string MODE_REGISTER = 'register_mode';

  public const string MODE_RESET_PASSWORD = 'reset_password_mode';

  public const string MODE_UPDATE = 'update_mode';

  private const int PSL_CACHE_TTL = 86400;

  // How long a list that could not be loaded is remembered before the next request tries again.
  private const int PSL_RETRY_TTL = 300;

  private bool $picture_scan_pending = false;

  public function __construct(
    ValidatorInterface $validator,
    TranslatorInterface $translator,
    private readonly UserManager $user_manager,
    private readonly PasswordHasherFactoryInterface $password_hasher_factory,
    private readonly CacheInterface $cache,
    private readonly LoggerInterface $logger,
    private readonly ContentSafetyScanner $content_safety_scanner,
    private readonly LinkDetector $link_detector,
  ) {
    parent::__construct($validator, $translator);
  }

  public function validateRegistration(RegisterRequest $request, string $locale): ValidationWrapper
  {
    $this->validateEmail($request->getEmail(), $locale, self::MODE_REGISTER);
    $this->validateUsername($request->getUsername(), $locale, self::MODE_REGISTER);
    $this->validatePassword($request->getPassword(), $locale, self::MODE_REGISTER);
    $age = $this->validateDateOfBirth($request->getDateOfBirth(), $locale);
    $this->validateParentEmail($age, $request->getParentEmail(), $request->getEmail(), $locale);
    $this->validateAbout($request->getAbout(), $locale);
    $this->validateCurrentlyWorkingOn($request->getCurrentlyWorkingOn(), $locale);

    if (!is_null($request->getPicture())) {
      $picture_out = null;
      $this->validateAndResizePicture($request->getPicture(), $picture_out, $locale);
      $request->setPicture($picture_out);
    }

    return $this->getValidationWrapper();
  }

  public function validateUpdateRequest(User $user, UpdateUserRequest $request, string $locale): ValidationWrapper
  {
    if (!is_null($request->getEmail()) && $user->getEmail() !== $request->getEmail()) {
      $this->validateEmail($request->getEmail(), $locale, self::MODE_UPDATE, $user);
      if (self::isSameEmail($request->getEmail(), $user->getParentEmail())) {
        $this->getValidationWrapper()->addError($this->__('api.registerUser.parentEmailSameAsUser', [], $locale), 'email');
      }
    }

    if (!is_null($request->getUsername()) && $user->getUsername() !== $request->getUsername()) {
      $this->validateUsername($request->getUsername(), $locale, self::MODE_UPDATE, $user);
    }

    // The email is where a password reset goes, so changing it needs the password too. A new spelling of the same
    // address is no change, and an account with only an OAuth sign-in has no password it knows.
    $new_email = $request->getEmail();
    $email_change = !is_null($new_email) && mb_strtolower($new_email) !== mb_strtolower((string) $user->getEmail());
    if (!is_null($request->getPassword()) || ($email_change && !$user->hasOnlyOAuthSignIn())) {
      $this->validateCurrentPassword($user, $request->getCurrentPassword(), $locale, self::MODE_UPDATE);
    }

    if (!is_null($request->getPassword())) {
      $this->validatePassword($request->getPassword(), $locale, self::MODE_UPDATE);
    }

    $this->validateAbout($request->getAbout(), $locale, $user->getAbout());
    $this->validateCurrentlyWorkingOn($request->getCurrentlyWorkingOn(), $locale);

    if (!is_null($request->getPicture())) {
      $picture_out = null;
      $this->validateAndResizePicture($request->getPicture(), $picture_out, $locale);
      $request->setPicture($picture_out);
    }

    return $this->getValidationWrapper();
  }

  public function validateResetPasswordRequest(ResetPasswordRequest $request, string $locale): ValidationWrapper
  {
    $this->validateEmail($request->getEmail(), $locale, self::MODE_RESET_PASSWORD);

    return $this->getValidationWrapper();
  }

  private function validateEmail(?string $email, string $locale, string $mode, ?User $current_user = null): void
  {
    $KEY = 'email';
    $emailParts = explode('.', (string) $email);
    $tld = strtolower(end($emailParts));

    if (self::MODE_UPDATE !== $mode && (is_null($email) || '' === trim($email))) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.emailMissing', [], $locale), $KEY);
    } elseif (self::MODE_UPDATE === $mode && '' === trim((string) $email)) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.emailEmpty', [], $locale), $KEY);
    } elseif (0 !== count($this->validate($email, new Email())) || mb_strlen((string) $email, 'UTF-8') > self::MAX_EMAIL_LENGTH) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.emailInvalid', [], $locale), $KEY);
    } elseif (!$this->isValidTLD($tld)) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.emailInvalid', [], $locale), $KEY);
    } elseif (self::MODE_RESET_PASSWORD !== $mode && $this->isUsedByAnotherUser($this->user_manager->findUserByEmail($email), $current_user)) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.emailAlreadyInUse', [], $locale), $KEY);
    } elseif (self::MODE_RESET_PASSWORD !== $mode && !self::isSameEmail($email, $current_user?->getEmail()) && $this->user_manager->isEmailSuspended((string) $email)) {
      // The same answer as for a taken email: it must not tell strangers who was suspended.
      $this->getValidationWrapper()->addError($this->__('api.registerUser.emailAlreadyInUse', [], $locale), $KEY);
    }
  }

  private function validateUsername(?string $username, string $locale, string $mode, ?User $current_user = null): void
  {
    $KEY = 'username';

    if (self::MODE_UPDATE !== $mode && (is_null($username) || '' === trim($username))) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.usernameMissing', [], $locale), $KEY);
    } elseif (self::MODE_UPDATE === $mode && '' === trim((string) $username)) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.usernameEmpty', [], $locale), $KEY);
    } elseif (null !== $violation = self::findUsernameViolation((string) $username, $this->link_detector)) {
      $this->getValidationWrapper()->addError($this->__($violation, [], $locale), $KEY);
    } elseif ($this->isUsedByAnotherUser($this->user_manager->findUserByUsername($username), $current_user)) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.usernameAlreadyInUse', [], $locale), $KEY);
    }
  }

  /**
   * The rules a username has to meet, apart from being free. An OAuth sign-up derives the name from the provider's
   * display name, so it checks them too.
   *
   * @return string|null the translation key of the first broken rule
   */
  public static function findUsernameViolation(string $username, LinkDetector $link_detector): ?string
  {
    return match (true) {
      self::textLength($username) < self::MIN_USERNAME_LENGTH => 'api.registerUser.usernameTooShort',
      self::textLength($username) > self::MAX_USERNAME_LENGTH,
      self::canonicalUsernameLength($username) > self::MAX_USERNAME_LENGTH => 'api.registerUser.usernameTooLong',
      !self::isDisplayableUsername($username) => 'api.registerUser.usernameInvalid',
      false !== filter_var(str_replace(' ', '', $username), FILTER_VALIDATE_EMAIL) => 'api.registerUser.usernameContainsEmail',
      $link_detector->containsLink($username) => 'api.registerUser.usernameContainsLink',
      0 === strncasecmp($username, User::$SCRATCH_PREFIX, strlen(User::$SCRATCH_PREFIX)) => 'api.registerUser.usernameInvalid',
      default => null,
    };
  }

  /**
   * A username is shown as it is stored. Leading whitespace, control characters and invisible format characters
   * (zero-width spaces, direction overrides) would let a new account look exactly like an existing one, while the
   * lookup by username_canonical sees two different names.
   *
   * The zero-width non-joiner and joiner are part of how some scripts and emoji sequences are written, so they are
   * allowed only where they have a visible effect: between two letters of a script that uses them (Arabic, including
   * Persian, Syriac, N'Ko, Mongolian and the Indic scripts), and the joiner also between two emoji. Anywhere else,
   * for example between Latin or Han characters, they change nothing on screen.
   */
  private static function isDisplayableUsername(string $username): bool
  {
    if (!mb_check_encoding($username, 'UTF-8')) {
      return false;
    }

    if (1 === preg_match('/^\s|\s$|\p{Cc}|[^\P{Cf}\x{200C}\x{200D}]/u', $username)) {
      return false;
    }

    $joining_script = '[\p{Arabic}\p{Syriac}\p{Nko}\p{Mongolian}\p{Devanagari}\p{Bengali}\p{Gurmukhi}\p{Gujarati}'
      .'\p{Oriya}\p{Tamil}\p{Telugu}\p{Kannada}\p{Malayalam}\p{Sinhala}]';
    $emoji = '\p{Extended_Pictographic}';
    $without_allowed_joiners = preg_replace(
      [
        '/('.$joining_script.'\p{M}*)[\x{200C}\x{200D}](?='.$joining_script.')/u',
        '/('.$emoji.'[\x{FE0F}\x{1F3FB}-\x{1F3FF}]?)\x{200D}(?='.$emoji.')/u',
      ],
      '$1',
      $username
    );

    return null !== $without_allowed_joiners && 1 !== preg_match('/[\x{200C}\x{200D}]/u', $without_allowed_joiners);
  }

  /**
   * Lowercasing can make a username longer (İ becomes i plus a combining dot), and the canonical form has its own
   * column with the same limit.
   */
  private static function canonicalUsernameLength(string $username): int
  {
    return mb_strlen((string) new CanonicalFieldsUpdater()->canonicalizeUsername($username), 'UTF-8');
  }

  /**
   * Expects the text from UserApiProcessor::sanitizeAbout(), so the limit holds for what gets stored.
   *
   * An unchanged text is not checked: the profile form always sends it, so a longer one saved before there was a limit
   * would block every other change.
   */
  private function validateAbout(?string $about, string $locale, ?string $current_about = null): void
  {
    if (null === $about || self::textLength($about) <= User::MAX_ABOUT_LENGTH) {
      return;
    }

    // A browser sends the line breaks of a text area as LF, whatever was stored.
    if (str_replace("\r\n", "\n", $about) === str_replace("\r\n", "\n", (string) $current_about)) {
      return;
    }

    $this->getValidationWrapper()->addError($this->__('api.registerUser.aboutTooLong', [], $locale), 'about');
  }

  /**
   * Expects the text from UserApiProcessor::sanitizeCurrentlyWorkingOn(), so the limit holds for what gets stored.
   */
  private function validateCurrentlyWorkingOn(?string $currently_working_on, string $locale): void
  {
    if (null !== $currently_working_on && self::textLength($currently_working_on) > User::MAX_CURRENTLY_WORKING_ON_LENGTH) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.currentlyWorkingOnTooLong', [], $locale), 'currently_working_on');
    }
  }

  /**
   * The lookups ignore case, so a new spelling of your own username or email finds your own account.
   */
  private function isUsedByAnotherUser(?User $found_user, ?User $current_user): bool
  {
    return null !== $found_user && $found_user->getId() !== $current_user?->getId();
  }

  private function validatePassword(?string $password, string $locale, string $mode): void
  {
    $KEY = 'password';

    if (self::MODE_UPDATE !== $mode && (is_null($password) || '' === trim($password))) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.passwordMissing', [], $locale), $KEY);
    } elseif (self::MODE_UPDATE === $mode && '' === trim((string) $password)) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.passwordEmpty', [], $locale), $KEY);
    } elseif (strlen((string) $password) < self::MIN_PASSWORD_LENGTH) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.passwordTooShort', [], $locale), $KEY);
    } elseif (strlen((string) $password) > self::MAX_PASSWORD_LENGTH) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.passwordTooLong', [], $locale), $KEY);
    } elseif ('' === mb_detect_encoding((string) $password, 'ASCII', true) || '0' === mb_detect_encoding((string) $password, 'ASCII', true) || false === mb_detect_encoding((string) $password, 'ASCII', true)) {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.passwordInvalidChars', [], $locale), $KEY);
    }
  }

  private function validateCurrentPassword(User $user, ?string $current_password, string $locale, string $mode): void
  {
    $KEY = 'current_password';
    if (self::MODE_UPDATE === $mode) { // non-update mode doesn't need current password
      if (null === $current_password || '' === $current_password || '0' === $current_password) {
        $this->getValidationWrapper()->addError($this->__('api.updateUser.currentPasswordMissing', [], $locale), $KEY);
      } else {
        $password_hasher = $this->password_hasher_factory->getPasswordHasher($user);
        if (!$password_hasher->verify($user->getPassword(), $current_password)) {
          $this->getValidationWrapper()->addError($this->__('api.updateUser.currentPasswordWrong', [], $locale), $KEY);
        }
      }
    }
  }

  /** Whether the last validated picture was accepted without a scan because the scanner was unavailable. */
  public function isPictureScanPending(): bool
  {
    return $this->picture_scan_pending;
  }

  private function validateAndResizePicture(string $picture_in, ?string &$picture_out, string $locale): void
  {
    $this->picture_scan_pending = false;
    if ('' === $picture_in || '0' === $picture_in) {
      return;
    }

    $KEY = 'picture';
    $image_size = 300;

    $result = GeneralValidator::validateImageDataUrl($picture_in, true);
    if ($result instanceof \Imagick) {
      try {
        $result->cropThumbnailImage($image_size, $image_size);

        $resizedBlob = $result->getImageBlob();
        $scanResult = $this->content_safety_scanner->scanImageBlob($resizedBlob);
        if (!$scanResult->safe) {
          $this->getValidationWrapper()->addError($this->__('api.registerUser.pictureNsfw', [], $locale), $KEY);

          return;
        }

        $this->picture_scan_pending = $scanResult->unavailable;
        $picture_out = 'data:'.$result->getImageMimeType().';base64,'.base64_encode($resizedBlob);
      } catch (\ImagickException) {
        $this->getValidationWrapper()->addError($this->__('api.registerUser.pictureInvalid', [], $locale), $KEY);
      }
    } else {
      $this->getValidationWrapper()->addError($this->__('api.registerUser.pictureInvalid', [], $locale), $KEY);
    }
  }

  /**
   * @return array<string, true>
   */
  private function getValidTLDs(): array
  {
    return $this->cache->get('public_suffix_list_tlds', function (ItemInterface $item): array {
      // Only a loaded list is kept for a day: an empty one must not outlive the outage that caused it.
      $item->expiresAfter(self::PSL_RETRY_TTL);

      $validTLDs = [];

      try {
        $pslFile = $this->fetchPublicSuffixList();
      } catch (\Exception $e) {
        $this->logger->warning('Failed to fetch Public Suffix List: '.$e->getMessage());

        return $validTLDs;
      }

      if (false === $pslFile) {
        $this->logger->warning('Failed to fetch Public Suffix List: file_get_contents returned false');

        return $validTLDs;
      }

      $pslLines = explode("\n", $pslFile);

      foreach ($pslLines as $line) {
        $line = trim($line);
        if ('' === $line || '/' === $line[0] || '!' === $line[0]) {
          continue;
        }

        $validTLDs[ltrim($line, '*.')] = true;
      }

      if ([] !== $validTLDs) {
        $item->expiresAfter(self::PSL_CACHE_TTL);
      }

      return $validTLDs;
    });
  }

  protected function fetchPublicSuffixList(): string|false
  {
    $context = stream_context_create(['http' => ['timeout' => 5, 'max_redirects' => 2]]);

    return @file_get_contents('https://publicsuffix.org/list/public_suffix_list.dat', false, $context);
  }

  private function isValidTLD(string $tld): bool
  {
    $valid_tlds = $this->getValidTLDs();

    // Without the list this check is only a typo guard that cannot tell: the address was already checked as an
    // email, and rejecting every address would stop all registrations until the list is back.
    return [] === $valid_tlds || isset($valid_tlds[$tld]);
  }

  /**
   * A real calendar date that is not in the future, or null. createFromFormat() alone rolls 2005-02-31 over to
   * March, and DateTime::diff() ignores the direction, so a future date would pass for the age of its distance.
   */
  public static function parseDateOfBirth(string $dob): ?\DateTimeImmutable
  {
    $date = \DateTimeImmutable::createFromFormat('Y-m-d|', $dob);
    if (false === $date || $date->format('Y-m-d') !== $dob || $date > new \DateTimeImmutable('today')) {
      return null;
    }

    return $date;
  }

  private function validateDateOfBirth(?string $dob, string $locale): ?int
  {
    if (null === $dob || '' === $dob) {
      $this->getValidationWrapper()->addError(
        $this->__('api.registerUser.dateOfBirthMissing', [], $locale),
        'date_of_birth'
      );

      return null;
    }

    $date = self::parseDateOfBirth($dob);
    if (!$date instanceof \DateTimeImmutable) {
      $this->getValidationWrapper()->addError(
        $this->__('api.registerUser.dateOfBirthInvalid', [], $locale),
        'date_of_birth'
      );

      return null;
    }

    $age = $date->diff(new \DateTimeImmutable('today'))->y;
    if ($age < self::MINIMUM_AGE) {
      $this->getValidationWrapper()->addError(
        $this->__('api.registerUser.tooYoung', [], $locale),
        'date_of_birth'
      );
    }

    return $age;
  }

  /**
   * A child and its parent need different addresses. Every place that sets one of the two compares them with this.
   */
  public static function isSameEmail(?string $email, ?string $other_email): bool
  {
    return null !== $email && null !== $other_email
      && mb_strtolower(trim($email)) === mb_strtolower(trim($other_email));
  }

  private function validateParentEmail(?int $age, ?string $parent_email, ?string $user_email, string $locale): void
  {
    if (null === $age || $age >= self::PARENTAL_CONSENT_AGE) {
      return;
    }

    if (null === $parent_email || '' === $parent_email) {
      $this->getValidationWrapper()->addError(
        $this->__('api.registerUser.parentEmailMissing', [], $locale),
        'parent_email'
      );

      return;
    }

    $violations = $this->validate($parent_email, new Email());
    if ($violations->count() > 0 || mb_strlen($parent_email, 'UTF-8') > self::MAX_PARENT_EMAIL_LENGTH) {
      $this->getValidationWrapper()->addError(
        $this->__('api.registerUser.parentEmailInvalid', [], $locale),
        'parent_email'
      );

      return;
    }

    if (self::isSameEmail($parent_email, $user_email)) {
      $this->getValidationWrapper()->addError(
        $this->__('api.registerUser.parentEmailSameAsUser', [], $locale),
        'parent_email'
      );
    }
  }

  private function validate(?string $value, ?Email $constraints = null): ConstraintViolationListInterface
  {
    return $this->validator->validate($value, $constraints);
  }
}
