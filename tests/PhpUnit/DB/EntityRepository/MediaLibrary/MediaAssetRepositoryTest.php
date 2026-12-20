<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\MediaLibrary;

use App\DB\EntityRepository\MediaLibrary\MediaAssetRepository;
use App\Storage\Images\ImageVariantGenerator;
use App\Storage\Images\RasterImage;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;

/**
 * @internal
 */
#[CoversClass(MediaAssetRepository::class)]
#[Group('unit')]
final class MediaAssetRepositoryTest extends TestCase
{
  private string $dir;

  private string|false $error_log = false;

  #[\Override]
  protected function setUp(): void
  {
    $this->dir = sys_get_temp_dir().'/media_asset_repository_'.bin2hex(random_bytes(4)).'/';
    // Failed thumbnails are logged; keep that out of the test output.
    $this->error_log = ini_set('error_log', $this->dir.'error.log');
  }

  #[\Override]
  protected function tearDown(): void
  {
    if (false !== $this->error_log) {
      ini_set('error_log', $this->error_log);
    }

    new Filesystem()->remove($this->dir);
  }

  #[DataProvider('provideSearches')]
  public function testTheSearchIsMatchedAsTyped(string $search, string $pattern): void
  {
    $this->assertSame($pattern, MediaAssetRepository::containsPattern($search));
  }

  public static function provideSearches(): \Generator
  {
    yield 'plain text' => ['Dog', '%Dog%'];
    yield 'percent sign' => ['100%', '%100\%%'];
    yield 'underscore' => ['my_cat', '%my\_cat%'];
    yield 'backslash' => ['a\b', '%a\\\b%'];
  }

  #[DataProvider('provideFilesThatAreNoPng')]
  public function testAFileRenamedToPngIsNotDecoded(string $bytes): void
  {
    $variants = $this->createMock(ImageVariantGenerator::class);
    $variants->expects($this->never())->method('generate');
    $repository = $this->repository($variants);
    file_put_contents($this->dir.'id.png', $bytes);

    $repository->createThumbnail('id', 'png');

    $this->assertFileDoesNotExist($this->dir.'thumbs/id.png');
  }

  public static function provideFilesThatAreNoPng(): \Generator
  {
    yield 'MVG' => ["push graphic-context\nviewbox 0 0 64 64\nimage over 0,0 0,0 'text:/etc/passwd'\npop graphic-context\n"];
    yield 'text' => ['just some text'];
    yield 'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"/>'];
    yield 'JPEG' => [self::image('jpeg', 64, 64)];
  }

  public function testARasterImageGetsAThumbnail(): void
  {
    $repository = $this->repository($this->createStub(ImageVariantGenerator::class));
    file_put_contents($this->dir.'id.png', self::image('png', 600, 400));

    $repository->createThumbnail('id', 'png');

    $thumbnail = RasterImage::readFile($this->dir.'thumbs/id.png', ['png']);
    $this->assertSame([300, 200], [$thumbnail->getImageWidth(), $thumbnail->getImageHeight()]);
  }

  public function testAnSvgThumbnailIsAPngRenderedByRsvg(): void
  {
    if (null === new ExecutableFinder()->find('rsvg-convert')) {
      $this->markTestSkipped('rsvg-convert is not installed (it is in the app image).');
    }

    $variants = $this->createMock(ImageVariantGenerator::class);
    $variants->expects($this->once())->method('generate')->with($this->dir.'thumbs/id.png', $this->dir.'thumbs/', 'id');
    $repository = $this->repository($variants);
    file_put_contents($this->dir.'id.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="50"><rect width="100" height="50" fill="red"/></svg>');

    $repository->createThumbnail('id', 'svg');

    $thumbnail = RasterImage::readFile($this->dir.'thumbs/id.png', ['png']);
    $this->assertSame([300, 150], [$thumbnail->getImageWidth(), $thumbnail->getImageHeight()]);
    $this->assertFileDoesNotExist($this->dir.'thumbs/id.svg');
    $this->assertStringStartsWith('resources/media/thumbs/id.png?', $repository->getThumbnailWebPath('id', 'svg'));
  }

  public function testRemovingAnSvgRemovesItsThumbnails(): void
  {
    $repository = $this->repository($this->createStub(ImageVariantGenerator::class));
    foreach (['id.svg', 'thumbs/id.png', 'thumbs/id.svg'] as $file) {
      file_put_contents($this->dir.$file, 'x');
    }

    $repository->removeFile('id', 'svg');

    $this->assertSame([], [...(glob($this->dir.'id.*') ?: []), ...(glob($this->dir.'thumbs/id.*') ?: [])]);
  }

  private function repository(ImageVariantGenerator $variants): MediaAssetRepository
  {
    return new MediaAssetRepository(
      new ParameterBag(['catrobat.media.dir' => $this->dir, 'catrobat.media.path' => 'resources/media/']),
      $this->createStub(ManagerRegistry::class),
      $variants,
    );
  }

  private static function image(string $format, int $width, int $height): string
  {
    $image = new \Imagick();
    $image->newImage($width, $height, new \ImagickPixel('red'), $format);

    return $image->getImageBlob();
  }
}
