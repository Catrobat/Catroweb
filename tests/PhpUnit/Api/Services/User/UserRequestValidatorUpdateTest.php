<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\User;

use App\Api\Services\User\UserRequestValidator;
use App\DB\Entity\User\User;
use App\Moderation\LinkDetector;
use App\Security\ContentSafety\ContentSafetyScanner;
use App\User\UserManager;
use OpenAPI\Server\Model\UpdateUserRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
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

    $errors = $this->validateUpdate(['email' => 'Catroweb@example.com'], $other_user);

    $this->assertSame(['email' => 'api.registerUser.emailAlreadyInUse'], $errors);
  }

  private function validateUpdate(array $request_data, User $found_user): array
  {
    $symfony_validator = $this->createStub(ValidatorInterface::class);
    $symfony_validator->method('validate')->willReturn(new ConstraintViolationList());
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnCallback(fn (string $id): string => $id);
    $user_manager = $this->createStub(UserManager::class);
    $user_manager->method('findUserByUsername')->willReturn($found_user);
    $user_manager->method('findUserByEmail')->willReturn($found_user);
    $cache = $this->createStub(CacheInterface::class);
    $cache->method('get')->willReturn(['com' => true]);

    $validator = new UserRequestValidator(
      $symfony_validator,
      $translator,
      $user_manager,
      $this->createStub(PasswordHasherFactoryInterface::class),
      $cache,
      $this->createStub(LoggerInterface::class),
      $this->createStub(ContentSafetyScanner::class),
      new LinkDetector(),
    );

    return $validator->validateUpdateRequest($this->user, new UpdateUserRequest($request_data), 'en')->getErrors();
  }

  private function createUser(string $id, string $username, string $email): User
  {
    $user = new User();
    $user->setId($id);
    $user->setUsername($username);
    $user->setEmail($email);

    return $user;
  }
}
