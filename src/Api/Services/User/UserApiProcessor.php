<?php

declare(strict_types=1);

namespace App\Api\Services\User;

use App\Api\Services\Base\AbstractApiProcessor;
use App\DB\Entity\User\User;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\System\Mail\MailerAdapter;
use App\User\UserAvatarService;
use App\User\UserManager;
use OpenAPI\Server\Model\RegisterRequest;
use OpenAPI\Server\Model\UpdateUserRequest;
use Symfony\Contracts\Translation\TranslatorInterface;

class UserApiProcessor extends AbstractApiProcessor
{
  private const int MAX_SANITIZE_ROUNDS = 4;

  public function __construct(
    private readonly UserManager $user_manager,
    private readonly TextSanitizer $textSanitizer,
    private readonly UserAvatarService $user_avatar_service,
    private readonly AutoModerationService $auto_moderation,
    private readonly MailerAdapter $mailer,
    private readonly TranslatorInterface $translator,
  ) {
  }

  /**
   * @throws \Exception
   */
  public function registerUser(RegisterRequest $request): User
  {
    $user = $this->user_manager->create();
    $user->setUsername($request->getUsername());
    $user->setEmail($request->getEmail());
    $user->setPlainPassword($request->getPassword());
    $user->setEnabled(true);
    $user->setVerified(false);

    $picture = $request->getPicture();
    if (null !== $picture && '' !== $picture && '0' !== $picture) {
      // Resize + safety scan happen once in UserRequestValidator::validateAndResizePicture.
      $user->setAvatar($picture);
      $this->user_avatar_service->storeFromDataUri($user, $picture);
    }

    if (null !== $request->getAbout() && '' !== $request->getAbout() && '0' !== $request->getAbout()) {
      $user->setAbout($this->textSanitizer->sanitize($request->getAbout()));
    }

    $currently_working_on = $request->getCurrentlyWorkingOn();
    if (null !== $currently_working_on && '' !== $currently_working_on && '0' !== $currently_working_on) {
      $user->setCurrentlyWorkingOn($this->sanitizeCurrentlyWorkingOn($currently_working_on));
    }

    $dobString = $request->getDateOfBirth();
    $dob = (null !== $dobString && '' !== $dobString)
      ? \DateTimeImmutable::createFromFormat('Y-m-d|', $dobString) : false;

    if (false !== $dob) {
      $user->setDateOfBirth(\DateTime::createFromImmutable($dob));
      $age = $dob->diff(new \DateTimeImmutable('today'))->y;
      $user->setMinor($age < 16);

      $needsConsent = $age < UserRequestValidator::PARENTAL_CONSENT_AGE;
      $user->setConsentStatus($needsConsent ? 'pending' : 'not_required');

      $parentEmail = $request->getParentEmail();
      if ($needsConsent && null !== $parentEmail && '' !== $parentEmail) {
        $user->setParentEmail($parentEmail);
      }
    }

    $this->user_manager->updateUser($user);
    $this->auto_moderation->flagUserProfile($user);

    return $user;
  }

  public function deleteUser(User $user): void
  {
    $this->user_manager->delete($user);
  }

  public function updateUser(User $user, UpdateUserRequest $request): void
  {
    $previous_email = $user->getEmail();
    $previous_email_verified = $user->isVerified();
    $previous_username = $user->getUsername();
    if (null !== $request->getEmail() && '' !== $request->getEmail() && '0' !== $request->getEmail()) {
      $user->setEmail($request->getEmail());
    }

    if (null !== $request->getUsername() && '' !== $request->getUsername() && '0' !== $request->getUsername()) {
      $user->setUsername($request->getUsername());
    }

    if (null !== $request->getPassword() && '' !== $request->getPassword() && '0' !== $request->getPassword()) {
      $user->setPlainPassword($request->getPassword());
    }

    $picture = $request->getPicture();
    if (null !== $picture) {
      if ('' === $picture || '0' === $picture) {
        $user->setAvatar(null);
        $this->user_avatar_service->clearStoredAvatar($user);
      } else {
        // Resize + safety scan happen once in UserRequestValidator::validateAndResizePicture.
        $user->setAvatar($picture);
        $this->user_avatar_service->storeFromDataUri($user, $picture);
      }
    }

    if (!is_null($request->getAbout())) {
      $user->setAbout($this->textSanitizer->sanitize($request->getAbout()));
    }

    $currently_working_on = $request->getCurrentlyWorkingOn();
    if (null !== $currently_working_on) {
      $user->setCurrentlyWorkingOn($this->sanitizeCurrentlyWorkingOn($currently_working_on));
    }

    $this->user_manager->updateUser($user);
    if (null !== $request->getUsername() || null !== $request->getAbout() || null !== $request->getCurrentlyWorkingOn()) {
      $this->auto_moderation->flagUserProfile($user);
    }

    // Tells the previous address about the change, in case someone else made it. A new spelling of the same address is no change.
    // Only an address its owner verified: an unverified one may be a typo that belongs to someone else.
    if (null !== $previous_email && $previous_email_verified && mb_strtolower($previous_email) !== mb_strtolower((string) $user->getEmail())) {
      $this->mailer->send(
        $previous_email,
        $this->translator->trans('emailChanged.subject', [], 'catroweb'),
        'Email/EmailChangedEmail.html.twig',
        ['username' => $previous_username], // the name the owner knows, even if this request renamed the account
        'verification' // sent together with the verification mail to the new address
      );
    }
  }

  /**
   * The column holds 255 characters, and the profile form stops there. A longer text from another client is cut
   * instead of failing the update with a database error. It is cut to twice the length before sanitizing, so the
   * sanitizer doesn't run on input of any size.
   *
   * Redaction can make the text longer, and cutting it can complete something the sanitizer had left alone, like a
   * phone number that was followed by a letter. So whatever is cut is sanitized again. When a redaction at the new
   * end makes it too long once more, the next cut ends inside the replacement text, which the sanitizer leaves as it
   * is, so this settles after a round or two. If it ever doesn't, nothing unchecked is stored.
   */
  private function sanitizeCurrentlyWorkingOn(string $text): string
  {
    $max_length = User::MAX_CURRENTLY_WORKING_ON_LENGTH;
    $text = mb_substr($text, 0, 2 * $max_length, 'UTF-8');

    for ($round = 0; $round < self::MAX_SANITIZE_ROUNDS; ++$round) {
      $text = (string) $this->textSanitizer->sanitize($text);
      if (mb_strlen($text, 'UTF-8') <= $max_length) {
        return $text;
      }

      $text = mb_substr($text, 0, $max_length, 'UTF-8');
    }

    return '';
  }
}
