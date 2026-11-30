<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User;

use App\DB\Entity\User\User;
use App\Storage\Images\ImageVariantGenerator;
use App\Storage\Images\ImageVariantUrlBuilder;
use App\User\UserAvatarService;
use Doctrine\ORM\EntityManagerInterface;
use OpenAPI\Server\Model\ImageVariants;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * @internal
 */
#[CoversClass(UserAvatarService::class)]
class UserAvatarServiceTest extends TestCase
{
  private ParameterBagInterface $parameter_bag;

  private string $resources_dir = '/var/catroweb/public/resources';

  #[\Override]
  protected function setUp(): void
  {
    $this->parameter_bag = $this->createStub(ParameterBagInterface::class);
    $this->parameter_bag->method('get')
      ->willReturn($this->resources_dir)
    ;
  }

  private function createService(
    ?ImageVariantUrlBuilder $url_builder = null,
    ?ImageVariantGenerator $generator = null,
    ?EntityManagerInterface $entity_manager = null,
    ?ParameterBagInterface $parameter_bag = null,
  ): UserAvatarService {
    return new UserAvatarService(
      $url_builder ?? $this->createStub(ImageVariantUrlBuilder::class),
      $generator ?? $this->createStub(ImageVariantGenerator::class),
      $entity_manager ?? $this->createStub(EntityManagerInterface::class),
      $parameter_bag ?? $this->parameter_bag,
    );
  }

  public function testGetStorageDirAndPublicPath(): void
  {
    $service = $this->createService();
    Assert::assertSame('/var/catroweb/public/resources/images/users/', $service->getStorageDir());
    Assert::assertSame('resources/images/users/', $service->getPublicPath());
  }

  public function testNormalizesWindowsBackslashesInResourcesDir(): void
  {
    $windows_path = 'C:/Catroweb/public/resources/';
    $parameter_bag = $this->createStub(ParameterBagInterface::class);
    $parameter_bag->method('get')
      ->willReturn(str_replace('/', '\\', $windows_path))
    ;

    $service = $this->createService(parameter_bag: $parameter_bag);

    Assert::assertSame('C:/Catroweb/public/resources/images/users/', $service->getStorageDir());
  }

  public function testGetVariantsReturnsNullWhenUserIsNull(): void
  {
    $service = $this->createService();
    Assert::assertNull($service->getVariants(null));
  }

  public function testGetVariantsReturnsNullWhenUserHasNoAvatarKey(): void
  {
    $service = $this->createService();
    $user = new User();
    $user->setAvatarKey(null);

    Assert::assertNull($service->getVariants($user));

    $user->setAvatarKey('');
    Assert::assertNull($service->getVariants($user));
  }

  public function testGetVariantsReturnsImageVariantsWhenUserHasAvatarKey(): void
  {
    $user = new User();
    $user->setAvatarKey('test-avatar-key');

    $expected_variants = new ImageVariants();
    $url_builder = $this->createMock(ImageVariantUrlBuilder::class);
    $url_builder->expects(self::once())
      ->method('build')
      ->with('/var/catroweb/public/resources/images/users/', 'resources/images/users/', 'test-avatar-key')
      ->willReturn($expected_variants)
    ;

    $service = $this->createService(url_builder: $url_builder);
    $result = $service->getVariants($user);
    Assert::assertSame($expected_variants, $result);
  }

  public function testGetVariantsByIdReturnsNullWhenIdIsEmptyOrNotFound(): void
  {
    $service = $this->createService();
    Assert::assertNull($service->getVariantsById(null));
    Assert::assertNull($service->getVariantsById(''));

    $entity_manager = $this->createMock(EntityManagerInterface::class);
    $entity_manager->expects(self::once())
      ->method('find')
      ->with(User::class, '999')
      ->willReturn(null)
    ;

    $service = $this->createService(entity_manager: $entity_manager);
    Assert::assertNull($service->getVariantsById('999'));
  }

  public function testGetVariantsByIdReturnsVariantsWhenUserFound(): void
  {
    $user = new User();
    $user->setAvatarKey('found-avatar-key');

    $entity_manager = $this->createMock(EntityManagerInterface::class);
    $entity_manager->expects(self::once())
      ->method('find')
      ->with(User::class, '42')
      ->willReturn($user)
    ;

    $expected_variants = new ImageVariants();
    $url_builder = $this->createMock(ImageVariantUrlBuilder::class);
    $url_builder->expects(self::once())
      ->method('build')
      ->with('/var/catroweb/public/resources/images/users/', 'resources/images/users/', 'found-avatar-key')
      ->willReturn($expected_variants)
    ;

    $service = $this->createService(url_builder: $url_builder, entity_manager: $entity_manager);
    Assert::assertSame($expected_variants, $service->getVariantsById('42'));
  }

  public function testStoreFromDataUriReturnsNullOnInvalidDataUriOrBase64(): void
  {
    $service = $this->createService();
    $user = new User();
    $user->setId('42');

    Assert::assertNull($service->storeFromDataUri($user, 'not-a-data-uri'));
    Assert::assertNull($service->storeFromDataUri($user, 'data:image/png;base64,!!!invalid-base64'));
  }

  public function testStoreFromDataUriGeneratesAvatarAndStampsKeyOnUser(): void
  {
    $user = new User();
    $user->setId('42');
    $data_uri = 'data:image/png;base64,'.base64_encode('fake-png-binary-content');

    $generator = $this->createMock(ImageVariantGenerator::class);
    $generator->expects(self::once())
      ->method('generate')
      ->willReturn([])
    ;

    $service = $this->createService(generator: $generator);
    $new_key = $service->storeFromDataUri($user, $data_uri);

    Assert::assertNotNull($new_key);
    Assert::assertSame($new_key, $user->getAvatarKey());
  }

  public function testStoreFromDataUriRemovesPreviousAvatarOnlyAfterSuccessfulGeneration(): void
  {
    $user = new User();
    $user->setId('42');
    $user->setAvatarKey('old-avatar-key');

    $data_uri = 'data:image/png;base64,'.base64_encode('fake-png-binary-content');

    $call_order = [];

    $generator = $this->createMock(ImageVariantGenerator::class);
    $generator->expects(self::once())
      ->method('generate')
      ->willReturnCallback(function () use (&$call_order): array {
        $call_order[] = 'generate';

        return [];
      })
    ;

    $generator->expects(self::once())
      ->method('remove')
      ->with('/var/catroweb/public/resources/images/users/', 'old-avatar-key')
      ->willReturnCallback(function () use (&$call_order): void {
        $call_order[] = 'remove';
      })
    ;

    $service = $this->createService(generator: $generator);
    $new_key = $service->storeFromDataUri($user, $data_uri);

    Assert::assertNotNull($new_key);
    Assert::assertSame($new_key, $user->getAvatarKey());
    Assert::assertSame(['generate', 'remove'], $call_order, 'Previous avatar must be removed only AFTER generate succeeds');
  }

  public function testStoreFromDataUriPreservesPreviousAvatarWhenGenerationFails(): void
  {
    $user = new User();
    $user->setId('42');
    $user->setAvatarKey('original-avatar-key');

    $data_uri = 'data:image/png;base64,'.base64_encode('corrupt-image-content');

    $generator = $this->createMock(ImageVariantGenerator::class);
    $generator->expects(self::once())
      ->method('generate')
      ->willThrowException(new \RuntimeException('Imagick failed to encode variant'))
    ;

    $generator->expects(self::never())
      ->method('remove')
    ;

    $service = $this->createService(generator: $generator);

    try {
      $service->storeFromDataUri($user, $data_uri);
      Assert::fail('Expected RuntimeException was not thrown');
    } catch (\RuntimeException $e) {
      Assert::assertSame('Imagick failed to encode variant', $e->getMessage());
    }

    Assert::assertSame('original-avatar-key', $user->getAvatarKey());
  }

  public function testClearStoredAvatarRemovesAvatarAndSetsKeyToNull(): void
  {
    $user = new User();
    $user->setId('42');
    $user->setAvatarKey('key-to-clear');

    $generator = $this->createMock(ImageVariantGenerator::class);
    $generator->expects(self::once())
      ->method('remove')
      ->with('/var/catroweb/public/resources/images/users/', 'key-to-clear')
    ;

    $service = $this->createService(generator: $generator);
    $service->clearStoredAvatar($user);

    Assert::assertNull($user->getAvatarKey());
  }

  public function testClearStoredAvatarDoesNothingIfKeyAlreadyNull(): void
  {
    $user = new User();
    $user->setId('42');
    $user->setAvatarKey(null);

    $generator = $this->createMock(ImageVariantGenerator::class);
    $generator->expects(self::never())
      ->method('remove')
    ;

    $service = $this->createService(generator: $generator);
    $service->clearStoredAvatar($user);

    Assert::assertNull($user->getAvatarKey());
  }
}
