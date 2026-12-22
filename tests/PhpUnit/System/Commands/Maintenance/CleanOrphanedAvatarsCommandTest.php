<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\Maintenance;

use App\DB\Entity\User\User;
use App\Storage\Images\ImageVariantGenerator;
use App\Storage\Images\ImageVariantLayout;
use App\Storage\Images\ImageVariantUrlBuilder;
use App\System\Commands\Maintenance\CleanOrphanedAvatarsCommand;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\UserAvatarService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * @internal
 */
#[CoversClass(CleanOrphanedAvatarsCommand::class)]
final class CleanOrphanedAvatarsCommandTest extends KernelTestCase
{
  private string $resources_dir = '';

  #[\Override]
  protected function setUp(): void
  {
    // A directory of its own: the command deletes every unclaimed avatar file it finds, also those of a dev setup
    $this->resources_dir = sys_get_temp_dir().'/catroweb-avatars-'.bin2hex(random_bytes(4));
    mkdir($this->resources_dir.'/images/users', 0775, true);
  }

  #[\Override]
  protected function tearDown(): void
  {
    foreach (glob($this->resources_dir.'/images/users/*') ?: [] as $file) {
      @unlink($file);
    }
    @rmdir($this->resources_dir.'/images/users');
    @rmdir($this->resources_dir.'/images');
    @rmdir($this->resources_dir);
    parent::tearDown();
  }

  public function testDeletesOnlyOldFilesNoUserPointsTo(): void
  {
    self::bootKernel();
    $container = self::getContainer();
    $em = $container->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $avatars = new UserAvatarService(
      $this->createStub(ImageVariantUrlBuilder::class),
      new ImageVariantGenerator(),
      $em,
      new ParameterBag(['catrobat.resources.dir' => $this->resources_dir]),
    );
    $users = $container->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);

    $user = $users->insertUser(['name' => 'avatar'.uniqid()]);
    $used_key = $user->getId().'-'.bin2hex(random_bytes(4));
    $user->setAvatarKey($used_key);
    $em->flush();

    $orphan_key = 'deleted-user-'.bin2hex(random_bytes(4));
    $fresh_key = 'fresh-upload-'.bin2hex(random_bytes(4));
    $this->createFiles($avatars, $used_key, '-3 days');
    $this->createFiles($avatars, $orphan_key, '-3 days');
    $this->createFiles($avatars, $fresh_key, 'now');

    $command = new CleanOrphanedAvatarsCommand($em, $avatars, new NullLogger());

    $dry = new CommandTester($command);
    $dry->execute(['--dry-run' => true]);
    $this->assertStringContainsString('would be deleted', $dry->getDisplay());
    $this->assertSame(12, $this->countFiles($avatars, $orphan_key));

    $run = new CommandTester($command);
    $this->assertSame(0, $run->execute([]));

    $this->assertSame(0, $this->countFiles($avatars, $orphan_key));
    $this->assertSame(12, $this->countFiles($avatars, $used_key));
    $this->assertSame(12, $this->countFiles($avatars, $fresh_key));
    $this->assertInstanceOf(User::class, $em->find(User::class, $user->getId()));
  }

  private function createFiles(UserAvatarService $avatars, string $key, string $modified): void
  {
    foreach (ImageVariantLayout::allVariantFiles($key) as $file) {
      $path = $avatars->getStorageDir().$file['filename'];
      file_put_contents($path, 'x');
      touch($path, new \DateTime($modified)->getTimestamp());
    }
  }

  private function countFiles(UserAvatarService $avatars, string $key): int
  {
    return count(glob($avatars->getStorageDir().$key.'-*') ?: []);
  }
}
