<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Studio\EntityListener;

use App\DB\Entity\Studio\Studio;
use App\Storage\Images\ImageVariantLayout;
use App\Studio\EntityListener\StudioCoverRemovalListener;
use App\Studio\StudioManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(StudioCoverRemovalListener::class)]
#[Group('integration')]
final class StudioCoverRemovalListenerTest extends KernelTestCase
{
  private EntityManagerInterface $em;

  private StudioManager $studio_manager;

  /** @var list<string> */
  private array $created_files = [];

  #[\Override]
  protected function setUp(): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $this->em = $em;
    $studio_manager = self::getContainer()->get(StudioManager::class);
    $this->assertInstanceOf(StudioManager::class, $studio_manager);
    $this->studio_manager = $studio_manager;
  }

  #[\Override]
  protected function tearDown(): void
  {
    foreach ($this->created_files as $file) {
      @unlink($file);
    }
    parent::tearDown();
  }

  public function testRemovingAStudioDeletesItsCoverAndOnlyThat(): void
  {
    $removed = $this->insertStudioWithCover();
    $kept = $this->insertStudioWithCover();
    $removed_key = (string) $removed->getCoverAssetPath();
    $kept_key = (string) $kept->getCoverAssetPath();

    $this->em->remove($removed);
    $this->em->flush();

    $this->assertSame(0, $this->countFiles($removed_key));
    $this->assertSame(12, $this->countFiles($kept_key));
  }

  public function testKeepsTheCoverOfAStudioThatStillExistsAfterAFailedFlush(): void
  {
    $studio = $this->insertStudioWithCover();
    $key = (string) $studio->getCoverAssetPath();
    $listener = self::getContainer()->get(StudioCoverRemovalListener::class);
    $this->assertInstanceOf(StudioCoverRemovalListener::class, $listener);

    // The removal was noted, but the flush rolled back: the studio row is still there
    $listener->postRemove($studio, new PostRemoveEventArgs($studio, $this->em));
    $listener->postFlush(new PostFlushEventArgs($this->em));

    $this->assertSame(12, $this->countFiles($key));
  }

  public function testAStudioWithoutCoverIsRemovedWithoutError(): void
  {
    $studio = new Studio();
    $studio->setName('nocover_'.uniqid());
    $studio->setDescription('')->setCreatedOn(new \DateTime());
    $this->em->persist($studio);
    $this->em->flush();
    $id = $studio->getId();

    $this->em->remove($studio);
    $this->em->flush();

    $this->assertNotInstanceOf(Studio::class, $this->em->find(Studio::class, $id));
  }

  private function insertStudioWithCover(): Studio
  {
    $key = 'cover-'.bin2hex(random_bytes(4));
    $studio = new Studio();
    $studio->setName('cover_'.uniqid());
    $studio->setDescription('')->setCreatedOn(new \DateTime());
    $studio->setCoverAssetPath($key);
    $this->em->persist($studio);
    $this->em->flush();

    $directory = $this->studio_manager->getStudioCoverDir();
    if (!is_dir($directory)) {
      mkdir($directory, 0775, true);
    }
    foreach (ImageVariantLayout::allVariantFiles($key) as $file) {
      $path = $directory.$file['filename'];
      file_put_contents($path, 'x');
      $this->created_files[] = $path;
    }

    return $studio;
  }

  private function countFiles(string $key): int
  {
    return count(glob($this->studio_manager->getStudioCoverDir().$key.'-*') ?: []);
  }
}
