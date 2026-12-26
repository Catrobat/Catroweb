<?php

declare(strict_types=1);

namespace Tests\PhpUnit\MediaLibrary\EntityListener;

use App\DB\Entity\MediaLibrary\MediaAsset;
use App\DB\Entity\MediaLibrary\MediaCategory;
use App\DB\EntityRepository\MediaLibrary\MediaAssetRepository;
use App\MediaLibrary\EntityListener\MediaAssetFileRemovalListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(MediaAssetFileRemovalListener::class)]
#[Group('integration')]
final class MediaAssetFileRemovalListenerTest extends KernelTestCase
{
  private EntityManagerInterface $em;

  private MediaAssetRepository $repository;

  /** @var list<string> */
  private array $created_files = [];

  #[\Override]
  protected function setUp(): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $this->em = $em;
    $repository = self::getContainer()->get(MediaAssetRepository::class);
    $this->assertInstanceOf(MediaAssetRepository::class, $repository);
    $this->repository = $repository;
  }

  #[\Override]
  protected function tearDown(): void
  {
    foreach ($this->created_files as $file) {
      @unlink($file);
    }
    parent::tearDown();
  }

  public function testRemovingAnAssetDeletesItsFileAndThumbnailAndOnlyThose(): void
  {
    $category = $this->insertCategory();
    $removed = $this->insertAssetWithFiles($category);
    $kept = $this->insertAssetWithFiles($category);
    $removed_files = $this->filesOf($removed);
    $kept_files = $this->filesOf($kept);

    $this->em->remove($removed);
    $this->em->flush();

    foreach ($removed_files as $file) {
      $this->assertFileDoesNotExist($file);
    }
    foreach ($kept_files as $file) {
      $this->assertFileExists($file);
    }
  }

  public function testKeepsTheFilesOfAnAssetThatStillExistsAfterAFailedFlush(): void
  {
    $asset = $this->insertAssetWithFiles($this->insertCategory());
    $files = $this->filesOf($asset);
    $listener = self::getContainer()->get(MediaAssetFileRemovalListener::class);
    $this->assertInstanceOf(MediaAssetFileRemovalListener::class, $listener);

    // The removal was noted, but the flush rolled back: the row is still there
    $asset->setRemovedId($asset->getId());
    $listener->postRemove($asset, new PostRemoveEventArgs($asset, $this->em));
    $listener->postFlush(new PostFlushEventArgs($this->em));

    foreach ($files as $file) {
      $this->assertFileExists($file);
    }
  }

  private function insertCategory(): MediaCategory
  {
    $category = new MediaCategory();
    $category->setName('Category '.uniqid());
    $this->em->persist($category);
    $this->em->flush();

    return $category;
  }

  private function insertAssetWithFiles(MediaCategory $category): MediaAsset
  {
    $asset = new MediaAsset();
    $asset->setName('Asset '.uniqid());
    $asset->setExtension('png');
    $asset->setCategory($category);
    $this->em->persist($asset);
    $this->em->flush();

    foreach ($this->filesOf($asset) as $file) {
      if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0775, true);
      }
      file_put_contents($file, 'x');
      $this->created_files[] = $file;
    }

    return $asset;
  }

  /**
   * @return list<string>
   */
  private function filesOf(MediaAsset $asset): array
  {
    $id = $asset->getRemovedId() ?? $asset->getId();

    return [
      $this->repository->getMediaDir().$id.'.png',
      $this->repository->getThumbnailDir().$id.'.png',
    ];
  }
}
