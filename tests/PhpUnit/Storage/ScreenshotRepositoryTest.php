<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Storage;

use App\Storage\FileHelper;
use App\Storage\Images\ImageVariantGenerator;
use App\Storage\Images\ImageVariantLayout;
use App\Storage\ScreenshotRepository;
use App\System\Testing\PhpUnit\Extension\BootstrapExtension;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * @internal
 */
#[CoversClass(ScreenshotRepository::class)]
class ScreenshotRepositoryTest extends TestCase
{
  private string $screenshot_dir;

  private string $screenshot_base_url;

  private string $thumbnail_dir;

  private string $thumbnail_base_url;

  private string $hidden_dir;

  private string $tmp_dir;

  private string $tmp_extract_dir;

  private string $tmp_zip_dir;

  private Filesystem $filesystem;

  private ScreenshotRepository $screenshot_repository;

  private string $project_id;

  #[\Override]
  protected function setUp(): void
  {
    $this->screenshot_dir = BootstrapExtension::$CACHE_DIR.'screenshot_repository/';
    $this->thumbnail_dir = BootstrapExtension::$CACHE_DIR.'thumbnail_repository/';
    $this->hidden_dir = BootstrapExtension::$CACHE_DIR.'hidden/';
    $this->tmp_dir = BootstrapExtension::$CACHE_DIR.'tmp/';
    $this->tmp_extract_dir = BootstrapExtension::$CACHE_DIR.'extract/';
    $this->tmp_zip_dir = BootstrapExtension::$CACHE_DIR.'zips/';
    $this->screenshot_base_url = 'screenshots/';
    $this->thumbnail_base_url = 'thumbnails/';
    $this->filesystem = new Filesystem();
    $this->filesystem->mkdir($this->screenshot_dir);
    $this->filesystem->mkdir($this->thumbnail_dir);
    $this->filesystem->mkdir($this->tmp_dir);
    $this->filesystem->mkdir($this->tmp_extract_dir);
    $this->filesystem->mkdir($this->tmp_zip_dir);

    $this->project_id = 'test_id';
    $this->filesystem->mkdir($this->screenshot_dir.$this->project_id);
    $this->filesystem->mkdir($this->thumbnail_dir.$this->project_id);
    $this->filesystem->mkdir($this->tmp_dir.$this->project_id);
    $this->filesystem->mkdir($this->tmp_extract_dir.$this->project_id);
    $this->filesystem->mkdir($this->tmp_zip_dir.$this->project_id);

    $this->screenshot_repository = $this->createRepository(new LockFactory(new InMemoryStore()));
  }

  /**
   * @throws \Exception
   */
  #[\Override]
  protected function tearDown(): void
  {
    FileHelper::removeDirectory($this->screenshot_dir);
    FileHelper::removeDirectory($this->thumbnail_dir);
    FileHelper::removeDirectory($this->hidden_dir);
    FileHelper::removeDirectory($this->tmp_dir);
    FileHelper::removeDirectory($this->tmp_extract_dir);
    FileHelper::removeDirectory($this->tmp_zip_dir);
  }

  public function testThrowsAnExceptionIfGivenAnInvalidScreenshotDirectory(): void
  {
    $this->expectException(\Exception::class);
    new ScreenshotRepository(
      new ParameterBag([
        'catrobat.screenshot.dir' => __DIR__.'/invalid_directory/',
        'catrobat.screenshot.path' => $this->screenshot_base_url,
        'catrobat.thumbnail.dir' => $this->thumbnail_dir,
        'catrobat.thumbnail.path' => $this->thumbnail_base_url,
        'catrobat.hidden_images.dir' => $this->hidden_dir,
        'catrobat.upload.temp.dir' => $this->tmp_dir,
        'catrobat.file.extract.dir' => $this->tmp_extract_dir,
        'catrobat.file.storage.dir' => $this->tmp_zip_dir,
      ]),
      new ImageVariantGenerator(),
      new LockFactory(new InMemoryStore()),
    );
  }

  public function testThrowsAnExceptionIfGivenAnInvalidThumbnailDirectory(): void
  {
    $this->expectException(\Exception::class);
    new ScreenshotRepository(
      new ParameterBag([
        'catrobat.screenshot.dir' => $this->screenshot_dir,
        'catrobat.screenshot.path' => $this->screenshot_base_url,
        'catrobat.thumbnail.dir' => __DIR__.'/invalid_directory/',
        'catrobat.thumbnail.path' => $this->thumbnail_base_url,
        'catrobat.hidden_images.dir' => $this->hidden_dir,
        'catrobat.upload.temp.dir' => $this->tmp_dir,
        'catrobat.file.extract.dir' => $this->tmp_extract_dir,
        'catrobat.file.storage.dir' => $this->tmp_zip_dir,
      ]),
      new ImageVariantGenerator(),
      new LockFactory(new InMemoryStore()),
    );
  }

  /**
   * @throws \ImagickException
   */
  public function testStoresAScreenshot(): void
  {
    $filepath = BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/automatic_screenshot.png';
    Assert::assertFileDoesNotExist($this->screenshot_dir.'screen_'.$this->project_id.'.png');
    $this->screenshot_repository->saveProjectAssets($filepath, $this->project_id);
    Assert::assertFileExists($this->screenshot_dir.'screen_'.$this->project_id.'.png');
  }

  /**
   * @throws \ImagickException
   */
  public function testOverwriteScreenshot(): void
  {
    $filepath = BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/automatic_screenshot.png';
    Assert::assertFileDoesNotExist($this->tmp_extract_dir.'/'.$this->project_id.'/manual_screenshot.png');
    $this->screenshot_repository->saveProjectAssets($filepath, $this->project_id);
    Assert::assertFileExists($this->tmp_extract_dir.'/'.$this->project_id.'/manual_screenshot.png');
  }

  /**
   * @throws \ImagickException
   */
  public function testInvalidatesCachedProjectZipWhenScreenshotIsOverwritten(): void
  {
    $filepath = BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/automatic_screenshot.png';
    $cached_zip = $this->tmp_zip_dir.$this->project_id.'.catrobat';
    $this->filesystem->touch($cached_zip);
    Assert::assertFileExists($cached_zip);

    $this->screenshot_repository->saveProjectAssets($filepath, $this->project_id);

    Assert::assertFileDoesNotExist($cached_zip);
  }

  /**
   * @throws \ImagickException
   */
  public function testGeneratesAThumbnail(): void
  {
    $filepath = BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/automatic_screenshot.png';
    Assert::assertFileDoesNotExist($this->thumbnail_dir.'screen_'.$this->project_id.'.png');
    $this->screenshot_repository->saveProjectAssets($filepath, $this->project_id);
    Assert::assertFileExists($this->thumbnail_dir.'screen_'.$this->project_id.'.png');
  }

  /**
   * @throws \ImagickException
   */
  public function testReturnsTheUrlOfAScreenshot(): void
  {
    $filepath = BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/automatic_screenshot.png';
    $this->screenshot_repository->saveProjectAssets($filepath, $this->project_id);
    $web_path = $this->screenshot_repository->getScreenshotWebPath($this->project_id);
    $this->assertStringStartsWith($this->screenshot_base_url.'screen_'.$this->project_id.'.png', $web_path);
    $this->assertMatchesRegularExpression('/\?t=\d+$/', $web_path);
  }

  /**
   * @throws \ImagickException
   */
  public function testReturnsTheUrlOfAThumbnail(): void
  {
    $filepath = BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/automatic_screenshot.png';
    $this->screenshot_repository->saveProjectAssets($filepath, $this->project_id);
    $web_path = $this->screenshot_repository->getThumbnailWebPath($this->project_id);
    $this->assertStringStartsWith($this->thumbnail_base_url.'screen_'.$this->project_id.'.png', $web_path);
    $this->assertMatchesRegularExpression('/\?t=\d+$/', $web_path);
  }

  public function testDeletesAllTemporaryFilesFromUploadProcess(): void
  {
    $this->filesystem->touch($this->tmp_dir.'tmp_file.txt');
    $finder = new Finder();
    Assert::assertEquals(1, $finder->files()->in($this->tmp_dir)->count());
    $this->screenshot_repository->deleteTempFiles();
    Assert::assertEquals(0, $finder->files()->in($this->tmp_dir)->count());
  }

  public function testDeleteScreenshotRemovesPngAndAllVariants(): void
  {
    $png = $this->screenshot_dir.'screen_'.$this->project_id.'.png';
    $this->filesystem->touch($png);
    $basename = $this->screenshot_repository->getScreenshotVariantBasename($this->project_id);
    $variantPaths = [];
    foreach (ImageVariantLayout::allVariantFiles($basename) as $variant) {
      $path = $this->screenshot_dir.$variant['filename'];
      $this->filesystem->touch($path);
      $variantPaths[] = $path;
    }

    $this->screenshot_repository->deleteScreenshot($this->project_id);

    Assert::assertFileDoesNotExist($png);
    foreach ($variantPaths as $path) {
      Assert::assertFileDoesNotExist($path);
    }
  }

  public function testHiddenImagesLeaveThePublicFoldersAndComeBackWithNewLinks(): void
  {
    $this->screenshot_repository->saveProjectAssets(self::screenshot(), $this->project_id);
    $public_images = $this->publicImages();
    $this->assertContains('screenshot_repository/screen_test_id.png', $public_images);
    $this->assertContains('screenshot_repository/screen_test_id-card@1x.webp', $public_images);
    $this->assertContains('thumbnail_repository/screen_test_id.png', $public_images);
    // Copies left behind by earlier uploads.
    $this->filesystem->mkdir($this->tmp_dir.'thumb');
    $this->filesystem->touch([$this->tmp_dir.'screen_test_id.png', $this->tmp_dir.'thumb/screen_test_id.png'], time() - 7200);
    $this->filesystem->touch($this->screenshot_dir.'screen_test_id.png', time() - 60);
    $old_link = $this->screenshot_repository->getScreenshotWebPath($this->project_id);

    $this->assertTrue($this->hide());

    $this->assertSame([], $this->publicImages());
    $this->assertStringStartsWith('project-files/test_id/images/screenshots/screen_test_id.png?t=', $this->screenshot_repository->getScreenshotWebPath($this->project_id));
    $this->assertStringStartsWith('project-files/test_id/images/thumbnails/screen_test_id.png?t=', $this->screenshot_repository->getThumbnailWebPath($this->project_id));
    $this->assertFalse($this->hide(), 'nothing left to move');

    $this->assertTrue($this->show());

    $this->assertSame($public_images, $this->publicImages());
    $new_link = $this->screenshot_repository->getScreenshotWebPath($this->project_id);
    $this->assertStringStartsWith($this->screenshot_base_url.'screen_test_id.png?t=', $new_link);
    $this->assertNotSame($old_link, $new_link);
    $this->assertFalse($this->screenshot_repository->isHidden($this->project_id));
    $this->assertFalse($this->show(), 'nothing left to move');
  }

  /**
   * @param \Closure(ScreenshotRepository): void $save
   */
  #[DataProvider('provideWaysToSaveAnImage')]
  public function testImagesSavedForAHiddenProjectAreHiddenToo(\Closure $save): void
  {
    $this->hide();

    $save($this->screenshot_repository);

    $this->assertImagesAreSavedButHidden();
  }

  /**
   * @param \Closure(ScreenshotRepository): void $save
   */
  #[DataProvider('provideWaysToSaveAnImage')]
  public function testImagesSavedWhileAnotherRequestHidesTheProjectAreHiddenToo(\Closure $save): void
  {
    $save($this->createRepository($this->locksHeldBy($this->hide(...))));

    $this->assertImagesAreSavedButHidden();
  }

  /**
   * @return iterable<string, array{\Closure(ScreenshotRepository): void}>
   */
  public static function provideWaysToSaveAnImage(): iterable
  {
    yield 'upload' => [static function (ScreenshotRepository $repository): void {
      $repository->saveProjectAssetsTemp(self::screenshot(), 'test_id');
      $repository->makeTempProjectAssetsPerm('test_id');
    }];

    yield 'new screenshot' => [static function (ScreenshotRepository $repository): void {
      $data_url = 'data:image/png;base64,'.base64_encode((string) file_get_contents(self::screenshot())); // as the API gets it
      $repository->updateProjectAssets($data_url, 'test_id');
    }];
  }

  public function testAnUploadReplacesImagesThatAnotherRequestHasJustPutBack(): void
  {
    $this->filesystem->dumpFile($this->hidden_dir.'test_id/screenshots/screen_test_id.png', 'old');
    $this->filesystem->dumpFile($this->hidden_dir.'test_id/thumbnails/screen_test_id.png', 'old');
    $repository = $this->createRepository($this->locksHeldBy($this->show(...)));

    $repository->saveProjectAssetsTemp(self::screenshot(), $this->project_id);
    $repository->makeTempProjectAssetsPerm($this->project_id);

    $this->assertStringNotEqualsFile($this->screenshot_dir.'screen_test_id.png', 'old');
    $this->assertStringNotEqualsFile($this->thumbnail_dir.'screen_test_id.png', 'old');
  }

  public function testAsksWhetherTheProjectIsHiddenOnlyWhenItIsItsTurn(): void
  {
    $this->screenshot_repository->saveProjectAssets(self::screenshot(), $this->project_id);
    $is_hidden = false;
    $repository = $this->createRepository($this->locksHeldBy(static function () use (&$is_hidden): void {
      $is_hidden = true;
    }));

    $repository->sync($this->project_id, static function () use (&$is_hidden): bool {
      return $is_hidden;
    });

    $this->assertImagesAreSavedButHidden();
  }

  public function testANewScreenshotLeavesNoCopyInTheUploadFolder(): void
  {
    $this->screenshot_repository->updateProjectAssets(self::screenshot(), $this->project_id);

    $this->assertFileExists($this->screenshot_dir.'screen_test_id.png');
    $this->assertFileDoesNotExist($this->tmp_dir.'screen_test_id.png');
  }

  public function testTwoNewScreenshotsAtOnceDoNotDisturbEachOther(): void
  {
    $repository = $this->createRepository($this->locksHeldBy(function (): void {
      $this->screenshot_repository->updateProjectAssets(self::screenshot(), $this->project_id);
      $this->screenshot_repository->deleteScreenshot($this->project_id);
      $this->screenshot_repository->deleteThumbnail($this->project_id);
    }));

    $repository->updateProjectAssets(self::screenshot(), $this->project_id);

    $this->assertContains('screenshot_repository/screen_test_id.png', $this->publicImages());
    $this->assertContains('screenshot_repository/screen_test_id-card@1x.webp', $this->publicImages());
    $this->assertContains('thumbnail_repository/screen_test_id.png', $this->publicImages());
  }

  public function testADeletedScreenshotDoesNotComeBackAsAThumbnail(): void
  {
    $this->screenshot_repository->saveScreenshot(self::screenshot(), $this->project_id);
    $this->hide();
    $hidden_screenshot = $this->screenshot_repository->getScreenshotDir($this->project_id).'screen_test_id.png';
    $repository = $this->createRepository($this->locksHeldBy(function (): void {
      $this->screenshot_repository->deleteScreenshot($this->project_id);
      $this->screenshot_repository->deleteThumbnail($this->project_id);
    }));

    try {
      $repository->saveThumbnail($hidden_screenshot, $this->project_id);
      $this->fail('There is no screenshot left to make a thumbnail from.');
    } catch (\ImagickException) {
      $this->assertSame([], $this->publicImages());
    }
  }

  public function testDeletingRemovesHiddenImages(): void
  {
    $this->screenshot_repository->saveProjectAssets(self::screenshot(), $this->project_id);
    $this->hide();

    $this->screenshot_repository->deleteScreenshot($this->project_id);
    $this->assertNotNull($this->screenshot_repository->findImage($this->project_id, 'thumbnails', 'screen_test_id.png'));
    $this->screenshot_repository->deleteThumbnail($this->project_id);

    $this->assertSame([], $this->publicImages());
    $this->assertDirectoryDoesNotExist($this->hidden_dir.$this->project_id);
  }

  public function testFindsOnlyImagesOfTheProject(): void
  {
    $this->screenshot_repository->saveProjectAssets(self::screenshot(), $this->project_id);
    $this->hide();
    $hidden_dir = $this->hidden_dir.'test_id/';
    $this->filesystem->touch([$hidden_dir.'screenshots/screen_other.png', $hidden_dir.'secret.png']);

    $this->assertSame($hidden_dir.'screenshots/screen_test_id-thumb@2x.webp', $this->screenshot_repository->findImage('test_id', 'screenshots', 'screen_test_id-thumb@2x.webp'));
    $this->assertSame($hidden_dir.'thumbnails/screen_test_id.png', $this->screenshot_repository->findImage('test_id', 'thumbnails', 'screen_test_id.png'));
    $this->assertNull($this->screenshot_repository->findImage('test_id', 'thumbnails', 'screen_test_id-thumb@2x.webp'), 'thumbnails have no variants');
    $this->assertNull($this->screenshot_repository->findImage('test_id', 'screenshots', 'screen_other.png'));
    $this->assertNull($this->screenshot_repository->findImage('test_id', 'screenshots', '../secret.png'));
  }

  private function createRepository(LockFactory $locks): ScreenshotRepository
  {
    return new ScreenshotRepository(
      new ParameterBag([
        'catrobat.screenshot.dir' => $this->screenshot_dir,
        'catrobat.screenshot.path' => $this->screenshot_base_url,
        'catrobat.thumbnail.dir' => $this->thumbnail_dir,
        'catrobat.thumbnail.path' => $this->thumbnail_base_url,
        'catrobat.hidden_images.dir' => $this->hidden_dir,
        'catrobat.upload.temp.dir' => $this->tmp_dir,
        'catrobat.file.extract.dir' => $this->tmp_extract_dir,
        'catrobat.file.storage.dir' => $this->tmp_zip_dir,
      ]),
      new ImageVariantGenerator(),
      $locks,
      new \Psr\Log\NullLogger(),
    );
  }

  /**
   * Locks that another request holds first: it finishes its change while the first acquire() waits.
   */
  private function locksHeldBy(\Closure $other_request): LockFactory
  {
    return new LockFactory(new class($other_request) extends InMemoryStore {
      public function __construct(private ?\Closure $other_request)
      {
      }

      #[\Override]
      public function save(Key $key): void
      {
        $other_request = $this->other_request;
        $this->other_request = null;
        if (null !== $other_request) {
          $other_request();
        }
        parent::save($key);
      }
    });
  }

  private function hide(): bool
  {
    return $this->screenshot_repository->sync($this->project_id, static fn (): bool => true);
  }

  private function show(): bool
  {
    return $this->screenshot_repository->sync($this->project_id, static fn (): bool => false);
  }

  private function assertImagesAreSavedButHidden(): void
  {
    $this->assertSame([], $this->publicImages());
    $this->show();
    $this->assertContains('screenshot_repository/screen_test_id.png', $this->publicImages());
    $this->assertContains('screenshot_repository/screen_test_id-card@1x.webp', $this->publicImages());
    $this->assertContains('thumbnail_repository/screen_test_id.png', $this->publicImages());
  }

  private static function screenshot(): string
  {
    return BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/automatic_screenshot.png';
  }

  /**
   * @return list<string> every file in the public folders that shows the project
   */
  private function publicImages(): array
  {
    $files = [];
    foreach (new Finder()->files()->in([$this->screenshot_dir, $this->thumbnail_dir, $this->tmp_dir])->name('screen_test_id*') as $file) {
      $files[] = substr($file->getPathname(), strlen(BootstrapExtension::$CACHE_DIR));
    }
    sort($files);

    return $files;
  }

  public function testSaveProjectAssetsTempCreatesThumbSubdirectory(): void
  {
    $filepath = BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/automatic_screenshot.png';
    Assert::assertDirectoryDoesNotExist($this->tmp_dir.'thumb');

    $this->screenshot_repository->saveProjectAssetsTemp($filepath, $this->project_id);

    Assert::assertFileExists($this->tmp_dir.'screen_'.$this->project_id.'.png');
    Assert::assertFileExists($this->tmp_dir.'thumb/screen_'.$this->project_id.'.png');
  }

  public function testSaveScreenshotSkipsManualScreenshotAndPreservesZipWhenExtractDirMissing(): void
  {
    $extractDir = $this->tmp_extract_dir.$this->project_id;
    $this->filesystem->remove($extractDir);
    $cachedZip = $this->tmp_zip_dir.$this->project_id.'.catrobat';
    $this->filesystem->touch($cachedZip);
    $filepath = BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/automatic_screenshot.png';

    $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
    $logger->expects($this->once())->method('warning')->with(
      $this->anything(),
      ['project_id' => $this->project_id, 'extract_dir' => $extractDir],
    );

    $repository = new ScreenshotRepository(
      new ParameterBag([
        'catrobat.screenshot.dir' => $this->screenshot_dir,
        'catrobat.screenshot.path' => $this->screenshot_base_url,
        'catrobat.thumbnail.dir' => $this->thumbnail_dir,
        'catrobat.thumbnail.path' => $this->thumbnail_base_url,
        'catrobat.hidden_images.dir' => $this->hidden_dir,
        'catrobat.upload.temp.dir' => $this->tmp_dir,
        'catrobat.file.extract.dir' => $this->tmp_extract_dir,
        'catrobat.file.storage.dir' => $this->tmp_zip_dir,
      ]),
      new ImageVariantGenerator(),
      new LockFactory(new InMemoryStore()),
      $logger,
    );

    $repository->saveScreenshot($filepath, $this->project_id);

    Assert::assertFileExists($this->screenshot_dir.'screen_'.$this->project_id.'.png');
    Assert::assertFileExists($cachedZip);
  }
}
