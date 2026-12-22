<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User\EntityListener;

use App\DB\Entity\User\User;
use App\Storage\Images\ImageVariantLayout;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\EntityListener\UserAvatarRemovalListener;
use App\User\UserAvatarService;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(UserAvatarRemovalListener::class)]
final class UserAvatarRemovalListenerTest extends KernelTestCase
{
  /** @var list<string> */
  private array $created_files = [];

  #[\Override]
  protected function tearDown(): void
  {
    foreach ($this->created_files as $file) {
      @unlink($file);
    }
    parent::tearDown();
  }

  public function testDeletingTheAccountDeletesItsAvatarFilesAndOnlyThose(): void
  {
    [$em, $user_manager, $avatars] = $this->services();
    $deleted = $this->insertUserWithAvatar($avatars);
    $kept = $this->insertUserWithAvatar($avatars);
    $deleted_key = (string) $deleted->getAvatarKey();
    $kept_key = (string) $kept->getAvatarKey();

    $user_manager->delete($deleted);

    $this->assertSame(0, $this->countFiles($avatars, $deleted_key));
    $this->assertSame(12, $this->countFiles($avatars, $kept_key));
    $this->assertInstanceOf(User::class, $em->find(User::class, $kept->getId()));
  }

  public function testRemovingTheUserWithoutTheUserManagerDeletesTheFilesToo(): void
  {
    [$em, , $avatars] = $this->services();
    $user = $this->insertUserWithAvatar($avatars);
    $key = (string) $user->getAvatarKey();

    $em->remove($user);
    $em->flush();

    $this->assertSame(0, $this->countFiles($avatars, $key));
  }

  public function testAUserWithoutAvatarIsDeletedWithoutError(): void
  {
    [$em, $user_manager] = $this->services();
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $user = $users->insertUser(['name' => 'noavatar'.uniqid()]);
    $id = $user->getId();

    $user_manager->delete($user);

    $this->assertNotInstanceOf(User::class, $em->find(User::class, $id));
  }

  public function testKeepsTheFilesOfAKeyThatAUserStillHasAfterAFailedFlush(): void
  {
    [, , $avatars] = $this->services();
    $user = $this->insertUserWithAvatar($avatars);
    $key = (string) $user->getAvatarKey();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $listener = self::getContainer()->get(UserAvatarRemovalListener::class);
    $this->assertInstanceOf(UserAvatarRemovalListener::class, $listener);

    // The removal was noted, but the flush rolled back: the user row is still there
    $listener->postRemove($user, new PostRemoveEventArgs($user, $em));
    $listener->postFlush();

    $this->assertSame(12, $this->countFiles($avatars, $key));
  }

  /**
   * @return array{EntityManagerInterface, UserManager, UserAvatarService}
   */
  private function services(): array
  {
    self::bootKernel();
    $container = self::getContainer();
    $em = $container->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $user_manager = $container->get(UserManager::class);
    $this->assertInstanceOf(UserManager::class, $user_manager);
    $avatars = $container->get(UserAvatarService::class);
    $this->assertInstanceOf(UserAvatarService::class, $avatars);

    return [$em, $user_manager, $avatars];
  }

  private function insertUserWithAvatar(UserAvatarService $avatars): User
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $user = $users->insertUser(['name' => 'avatar'.uniqid()]);
    $key = $user->getId().'-'.bin2hex(random_bytes(4));
    $user->setAvatarKey($key);
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $em->flush();

    $directory = $avatars->getStorageDir();
    if (!is_dir($directory)) {
      mkdir($directory, 0775, true);
    }
    foreach (ImageVariantLayout::allVariantFiles($key) as $file) {
      $path = $directory.$file['filename'];
      file_put_contents($path, 'x');
      $this->created_files[] = $path;
    }

    return $user;
  }

  private function countFiles(UserAvatarService $avatars, string $key): int
  {
    return count(glob($avatars->getStorageDir().$key.'-*') ?: []);
  }
}
