<?php

declare(strict_types=1);

namespace App\Api\Services\User;

use App\Api\Services\Base\AbstractApiProcessor;
use App\DB\Entity\User\User;
use App\DB\Enum\ContentType;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\System\Mail\MailerAdapter;
use App\User\ReindexUserProjects;
use App\User\UserAvatarService;
use App\User\UserManager;
use OpenAPI\Server\Model\RegisterRequest;
use OpenAPI\Server\Model\UpdateUserRequest;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class UserApiProcessor extends AbstractApiProcessor
{
  public function __construct(
    private readonly UserManager $user_manager,
    private readonly TextSanitizer $textSanitizer,
    private readonly UserAvatarService $user_avatar_service,
    private readonly AutoModerationService $auto_moderation,
    private readonly MailerAdapter $mailer,
    private readonly TranslatorInterface $translator,
    private readonly MessageBusInterface $bus,
  ) {
  }

  /**
   * @param bool $scan_picture the picture could not be scanned at validation (UserRequestValidator::isPictureScanPending)
   *
   * @throws \Exception
   */
  public function registerUser(RegisterRequest $request, bool $scan_picture = false): User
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
      // The picture lives in the variant files (avatar_key) only: the legacy fos_user.avatar column is no longer written.
      $this->user_avatar_service->storeFromDataUri($user, $picture);
    }

    // Sanitized by sanitizeAbout() before validation.
    if (null !== $request->getAbout() && '' !== $request->getAbout() && '0' !== $request->getAbout()) {
      $user->setAbout($request->getAbout());
    }

    // Sanitized by sanitizeCurrentlyWorkingOn() before validation.
    if (null !== $request->getCurrentlyWorkingOn() && '' !== $request->getCurrentlyWorkingOn() && '0' !== $request->getCurrentlyWorkingOn()) {
      $user->setCurrentlyWorkingOn($request->getCurrentlyWorkingOn());
    }

    $dobString = $request->getDateOfBirth();
    $dob = (null !== $dobString && '' !== $dobString)
      ? \DateTimeImmutable::createFromFormat('Y-m-d|', $dobString) : false;

    if (false !== $dob) {
      $user->setDateOfBirth(\DateTime::createFromImmutable($dob));
      $age = $dob->diff(new \DateTimeImmutable('today'))->y;
      $user->setMinor($age < UserRequestValidator::MINOR_AGE);

      $needsConsent = $age < UserRequestValidator::PARENTAL_CONSENT_AGE;
      $user->setConsentStatus($needsConsent ? 'pending' : 'not_required');

      $parentEmail = $request->getParentEmail();
      if ($needsConsent && null !== $parentEmail && '' !== $parentEmail) {
        $user->setParentEmail($parentEmail);
      }
    }

    $this->user_manager->updateUser($user);
    $this->auto_moderation->flagUserProfile($user);
    if ($scan_picture) {
      $this->auto_moderation->queueImageScan(ContentType::User, (string) $user->getId());
    }

    return $user;
  }

  public function deleteUser(User $user): void
  {
    $this->user_manager->delete($user);
  }

  /**
   * @param bool $scan_picture see registerUser()
   */
  public function updateUser(User $user, UpdateUserRequest $request, bool $scan_picture = false): void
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
        // Only the variant files (avatar_key) are written; a legacy base64 value is dropped, it is stale from now on.
        if (null !== $this->user_avatar_service->storeFromDataUri($user, $picture)) {
          $user->setAvatar(null);
        }
      }
    }

    // Sanitized by sanitizeAbout() before validation.
    if (!is_null($request->getAbout())) {
      $user->setAbout($request->getAbout());
    }

    // Sanitized by sanitizeCurrentlyWorkingOn() before validation.
    if (!is_null($request->getCurrentlyWorkingOn())) {
      $user->setCurrentlyWorkingOn($request->getCurrentlyWorkingOn());
    }

    $this->user_manager->updateUser($user);
    if ($previous_username !== $user->getUsername()) {
      // The search index of each project carries the owner's username.
      $this->bus->dispatch(new ReindexUserProjects((string) $user->getId()));
    }

    if (null !== $request->getUsername() || null !== $request->getAbout() || null !== $request->getCurrentlyWorkingOn()) {
      $this->auto_moderation->flagUserProfile($user);
    }

    if ($scan_picture) {
      $this->auto_moderation->queueImageScan(ContentType::User, (string) $user->getId());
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

  public function sanitizeAbout(?string $text): ?string
  {
    return $this->sanitizeProfileText($text, User::MAX_ABOUT_LENGTH);
  }

  public function sanitizeCurrentlyWorkingOn(?string $text): ?string
  {
    return $this->sanitizeProfileText($text, User::MAX_CURRENTLY_WORKING_ON_LENGTH);
  }

  /**
   * Runs before validation: redaction can make the text longer, so its limit is checked on what gets stored.
   *
   * A text over twice the limit is returned as it is and fails validation: sanitizing costs more than linear time, so
   * it must not run on arbitrarily large input.
   */
  private function sanitizeProfileText(?string $text, int $max_length): ?string
  {
    if (null === $text || TextSanitizer::isTooLongToSanitize($text, $max_length)) {
      return $text;
    }

    return $this->textSanitizer->sanitize($text);
  }
}
