<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands;

use App\DB\EntityRepository\MediaLibrary\MediaAssetRepository;
use App\Storage\Images\ImageVariantGenerator;
use App\Storage\Images\RasterImage;
use App\System\Commands\BackfillMediaLibraryVariantsCommand;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;

/**
 * @internal
 */
#[CoversClass(BackfillMediaLibraryVariantsCommand::class)]
#[Group('unit')]
final class BackfillMediaLibraryVariantsCommandTest extends TestCase
{
  private const string SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="50"><rect width="100" height="50" fill="red"/></svg>';

  private string $dir;

  private string|false $error_log = false;

  #[\Override]
  protected function setUp(): void
  {
    $this->dir = sys_get_temp_dir().'/media_backfill_'.bin2hex(random_bytes(4)).'/';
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

  public function testAnOldSvgAssetGetsAPngThumbnail(): void
  {
    if (null === new ExecutableFinder()->find('rsvg-convert')) {
      $this->markTestSkipped('rsvg-convert is not installed (it is in the app image).');
    }

    $tester = $this->tester($this->createStub(ImageVariantGenerator::class));
    file_put_contents($this->dir.'id.svg', self::SVG);
    file_put_contents($this->dir.'thumbs/id.svg', self::SVG);

    $this->assertSame(Command::SUCCESS, $tester->execute([]));

    $thumbnail = RasterImage::readFile($this->dir.'thumbs/id.png', ['png']);
    $this->assertSame([300, 150], [$thumbnail->getImageWidth(), $thumbnail->getImageHeight()]);
    $this->assertFileDoesNotExist($this->dir.'thumbs/id.svg');
  }

  public function testADryRunOnlyCountsTheSvgThumbnails(): void
  {
    $tester = $this->tester($this->createStub(ImageVariantGenerator::class));
    file_put_contents($this->dir.'id.svg', self::SVG);
    file_put_contents($this->dir.'thumbs/id.svg', self::SVG);

    $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));

    $this->assertStringContainsString('SVG thumbnails to render: 1', $tester->getDisplay());
    $this->assertFileDoesNotExist($this->dir.'thumbs/id.png');
    $this->assertFileExists($this->dir.'thumbs/id.svg');
  }

  public function testAnSvgThatCannotBeRenderedFailsTheRunAndKeepsItsOldThumbnail(): void
  {
    $tester = $this->tester($this->createStub(ImageVariantGenerator::class));
    file_put_contents($this->dir.'id.svg', 'no svg');
    file_put_contents($this->dir.'thumbs/id.svg', self::SVG);

    $this->assertSame(Command::FAILURE, $tester->execute([]));

    $this->assertStringContainsString('id.svg: the SVG could not be rendered.', $tester->getDisplay());
    $this->assertFileExists($this->dir.'thumbs/id.svg');
  }

  public function testTheLimitCapsTheSvgThumbnails(): void
  {
    $tester = $this->tester($this->createStub(ImageVariantGenerator::class));
    foreach (['a', 'b', 'c'] as $id) {
      file_put_contents($this->dir.$id.'.svg', self::SVG);
    }

    $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true, '--limit' => '2']));

    $this->assertStringContainsString('SVG thumbnails to render: 2', $tester->getDisplay());
  }

  public function testAnSvgThatCannotBeRenderedDoesNotUseUpTheLimit(): void
  {
    if (null === new ExecutableFinder()->find('rsvg-convert')) {
      $this->markTestSkipped('rsvg-convert is not installed (it is in the app image).');
    }

    $tester = $this->tester($this->createStub(ImageVariantGenerator::class));
    // The SVGs are visited by name, so the bad one comes first and the good one still gets rendered.
    file_put_contents($this->dir.'bad.svg', 'no svg');
    file_put_contents($this->dir.'good.svg', self::SVG);

    $this->assertSame(Command::FAILURE, $tester->execute(['--limit' => '1']));

    $this->assertFileExists($this->dir.'thumbs/good.png');
    $this->assertFileDoesNotExist($this->dir.'thumbs/bad.png');
  }

  public function testTheSvgThumbnailsAreRenderedInOrderOfTheirNames(): void
  {
    if (null === new ExecutableFinder()->find('rsvg-convert')) {
      $this->markTestSkipped('rsvg-convert is not installed (it is in the app image).');
    }

    $tester = $this->tester($this->createStub(ImageVariantGenerator::class));
    foreach (['c', 'a', 'b'] as $id) {
      file_put_contents($this->dir.$id.'.svg', self::SVG);
    }

    $this->assertSame(Command::SUCCESS, $tester->execute(['--limit' => '2']));

    $this->assertFileExists($this->dir.'thumbs/a.png');
    $this->assertFileExists($this->dir.'thumbs/b.png');
    $this->assertFileDoesNotExist($this->dir.'thumbs/c.png');
  }

  public function testWhatIsLeftOfTheLimitGoesToTheVariantsOfTheOtherThumbnails(): void
  {
    if (null === new ExecutableFinder()->find('rsvg-convert')) {
      $this->markTestSkipped('rsvg-convert is not installed (it is in the app image).');
    }

    $variants = $this->createMock(ImageVariantGenerator::class);
    // Only the SVG's own thumbnail gets its variants: the limit is used up before the raster thumbnail's turn.
    $variants->expects($this->once())->method('generate')->with($this->anything(), $this->anything(), 'vector');
    $tester = $this->tester($variants);
    file_put_contents($this->dir.'vector.svg', self::SVG);
    file_put_contents($this->dir.'thumbs/raster.png', 'x');

    $this->assertSame(Command::SUCCESS, $tester->execute(['--limit' => '1']));

    $this->assertStringContainsString('The limit is used up by SVG thumbnails', $tester->getDisplay());
  }

  public function testSvgThumbnailsAreNoSourceOfVariants(): void
  {
    $variants = $this->createMock(ImageVariantGenerator::class);
    $variants->expects($this->never())->method('generate');
    $tester = $this->tester($variants);
    file_put_contents($this->dir.'thumbs/gone.svg', self::SVG);

    $this->assertSame(Command::SUCCESS, $tester->execute([]));
  }

  private function tester(ImageVariantGenerator $variants): CommandTester
  {
    $repository = new MediaAssetRepository(
      new ParameterBag(['catrobat.media.dir' => $this->dir, 'catrobat.media.path' => 'resources/media/']),
      $this->createStub(ManagerRegistry::class),
      $variants,
    );

    return new CommandTester(new BackfillMediaLibraryVariantsCommand($variants, $repository));
  }
}
