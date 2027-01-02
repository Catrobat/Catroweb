<?php

declare(strict_types=1);

namespace App\Security\OAuth;

use App\Api\Services\User\UserRequestValidator;
use App\DB\Entity\User\User;
use App\Moderation\LinkDetector;
use App\Security\PasswordGenerator;
use App\Security\SuspendedUserChecker;
use App\User\Achievements\AchievementManager;
use App\User\UserManager;
use HWI\Bundle\OAuthBundle\OAuth\Response\UserResponseInterface;
use HWI\Bundle\OAuthBundle\Security\Core\User\OAuthAwareUserProviderInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserInterface;

class HwiOauthUserProvider implements OAuthAwareUserProviderInterface
{
  protected array $properties = ['identifier' => 'id', 'google' => 'google_id', 'facebook' => 'facebook_id', 'apple' => 'apple_id'];

  public function __construct(
    protected UserManager $user_manager,
    private readonly AchievementManager $achievement_manager,
    private readonly LinkDetector $link_detector = new LinkDetector(),
  ) {
  }

  public function setProperties(array $properties): self
  {
    $this->properties = $properties;

    return $this;
  }

  /**
   * @throws \Exception
   */
  #[\Override]
  public function loadUserByOAuthUserResponse(UserResponseInterface $response): UserInterface
  {
    $username = $response->getUsername();
    // A missing id would turn the lookup below into `<owner>_id IS NULL` and match an arbitrary account.
    if (!is_string($username) || '' === trim($username)) {
      throw new CustomUserMessageAccountStatusException('The sign-in provider did not provide a user id.');
    }

    $user = $this->user_manager->findOneBy([$this->getProperty($response) => $username]);
    $service = $response->getResourceOwner()->getName();
    // make setter and getter names dynamic so we can use it for more services (Facebook, Google, Github)
    $setter_name = 'set'.ucfirst($service);
    $setter_id = $setter_name.'Id';
    $setter_access_token = $setter_name.'AccessToken';
    $access_token = $response->getAccessToken();
    // register new user
    if (!$user instanceof User) {
      // Linking or creating an account by email needs the provider to vouch for it.
      // Google's v1 userinfo says "verified_email"; Apple's id token says "email_verified" (bool or "true")
      $data = $response->getData();
      if (!filter_var($data['email_verified'] ?? $data['verified_email'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        throw new CustomUserMessageAccountStatusException('The sign-in provider has not verified this email address.');
      }

      $email = $response->getEmail();
      if (null === $email || '' === trim($email)) {
        throw new CustomUserMessageAccountStatusException('The sign-in provider did not provide an email address.');
      }

      $user = $this->user_manager->findUserByEmail($email);
      // if user with the given email doesnt exists create a new user
      $isNewUser = false;
      if (!$user instanceof User) {
        if ($this->user_manager->isEmailSuspended($email)) {
          throw new CustomUserMessageAccountStatusException(SuspendedUserChecker::MESSAGE_KEY);
        }

        $user = $this->user_manager->create();
        // generate random username for example user12345678, needs to be discussed
        $user->setUsername($this->createRandomUsername($response));
        $user->setEmail($email);
        $user->setEnabled(true);
        $user->setPassword(PasswordGenerator::generateRandomPassword());
        $user->setOauthUser(true);
        $user->setVerified(true);
        $isNewUser = true;
      } else {
        if (!$user->isEnabled()) {
          // Refused by SuspendedUserChecker::checkPreAuth(), so nothing is claimed or linked.
          return $user;
        }
        if ($user->getProfileHidden()) {
          // Web post-auth lets suspended accounts through to appeal; refuse unlinked OAuth here so nothing is claimed or linked.
          throw new CustomUserMessageAccountStatusException(SuspendedUserChecker::MESSAGE_KEY);
        }

        $this->user_manager->claimUnverifiedAccountForOAuth($user);
      }

      $user->{$setter_id}($username);
      $user->{$setter_access_token}($access_token);
      $this->user_manager->updateUser($user);

      if ($isNewUser) {
        $this->achievement_manager->unlockAchievementAccountVerification($user);
      }

      return $user;
    }

    // update access token
    $user->{$setter_access_token}($access_token);

    return $user;
  }

  private function createRandomUsername(UserResponseInterface $response): string
  {
    // The provider's display name is user-chosen, so it must meet the same rules as a name typed at registration
    $username_base = trim($response->getFirstName().$response->getLastName());
    if (null !== UserRequestValidator::findUsernameViolation($username_base, $this->link_detector)) {
      $username_base = 'user';
    }

    $username = $username_base;
    $user_number = 0;
    while ($this->user_manager->findUserByUsername($username) instanceof UserInterface) {
      ++$user_number;
      $username = $username_base.$user_number;
    }

    return $username;
  }

  /**
   * @throws \RuntimeException
   */
  protected function getProperty(UserResponseInterface $response): string
  {
    $resourceOwnerName = $response->getResourceOwner()->getName();

    if (!isset($this->properties[$resourceOwnerName])) {
      throw new \RuntimeException(sprintf("No property defined for entity for resource owner '%s'.", $resourceOwnerName));
    }

    return $this->properties[$resourceOwnerName];
  }
}
