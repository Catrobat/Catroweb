<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\CatrobatFile;

use App\Project\CatrobatFile\CatrobatFileCompressor;
use App\System\Testing\PhpUnit\Extension\BootstrapExtension;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[CoversClass(CatrobatFileCompressor::class)]
class CatrobatFileCompressorTest extends TestCase
{
  private CatrobatFileCompressor $catrobat_file_compressor;

  private Filesystem $filesystem;

  private string $temp_dir;

  #[\Override]
  protected function setUp(): void
  {
    $this->catrobat_file_compressor = new CatrobatFileCompressor();
    $this->filesystem = new Filesystem();
    $this->temp_dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'catrobat_compressor_test_'.bin2hex(random_bytes(6)).DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($this->temp_dir);
  }

  #[\Override]
  protected function tearDown(): void
  {
    if ($this->filesystem->exists($this->temp_dir)) {
      $this->filesystem->remove($this->temp_dir);
    }
  }

  public function testThrowsAnExceptionIfGivenAnInvalidCompressDirectory(): void
  {
    $this->expectException(\Exception::class);
    $this->catrobat_file_compressor->compress(__DIR__.'/invalid_directory/', BootstrapExtension::$CACHE_DIR.'base/', 'archivename');
  }

  /**
   * @throws \Exception
   */
  public function testCompressAValidDirectory(): void
  {
    $source_dir = $this->temp_dir.'source'.DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($source_dir);
    file_put_contents($source_dir.'code.xml', '<program></program>');

    $dest_dir = $this->temp_dir.'dest'.DIRECTORY_SEPARATOR;
    $result_path = $this->catrobat_file_compressor->compress($source_dir, $dest_dir, 'base');

    Assert::assertTrue(is_file($result_path));
    Assert::assertStringEndsWith('base.catrobat', $result_path);
  }

  public function testCompressDirectoryWithNestedFilesNormalizesZipEntrySeparators(): void
  {
    $source_dir = $this->temp_dir.'project'.DIRECTORY_SEPARATOR;
    $images_dir = $source_dir.'images'.DIRECTORY_SEPARATOR;
    $sounds_dir = $source_dir.'sounds'.DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir([$images_dir, $sounds_dir]);

    file_put_contents($source_dir.'code.xml', '<program><header><programName>Test</programName></header></program>');
    file_put_contents($images_dir.'icon.png', 'fake_image_bytes');
    file_put_contents($sounds_dir.'theme.mp3', 'fake_sound_bytes');

    $dest_dir = $this->temp_dir.'output'.DIRECTORY_SEPARATOR;
    $archive_path = $this->catrobat_file_compressor->compress($source_dir, $dest_dir, 'normalized_test');

    Assert::assertFileExists($archive_path);

    $zip = new \ZipArchive();
    $opened = $zip->open($archive_path);
    Assert::assertTrue(true === $opened, 'Failed to open created zip archive');

    $entry_names = [];
    for ($i = 0; $i < $zip->numFiles; ++$i) {
      $stat = $zip->statIndex($i);
      Assert::assertIsArray($stat);
      $name = $stat['name'];
      $entry_names[] = $name;
      // All archive paths must use forward slashes and never backslashes
      Assert::assertStringNotContainsString('\\', $name, 'Zip entry contains backslash: '.$name);
    }
    $zip->close();

    Assert::assertContains('code.xml', $entry_names);
    Assert::assertContains('images/icon.png', $entry_names);
    Assert::assertContains('sounds/theme.mp3', $entry_names);
  }

  public function testHandlesTrailingSlashesInDestinationWithoutDoubleSlashes(): void
  {
    $source_dir = $this->temp_dir.'source_trail'.DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($source_dir);
    file_put_contents($source_dir.'code.xml', '<program></program>');

    $dest_dir_with_slash = $this->temp_dir.'dest_trail/';
    $archive_path = $this->catrobat_file_compressor->compress($source_dir, $dest_dir_with_slash, 'trail');

    Assert::assertFileExists($archive_path);
    Assert::assertStringNotContainsString('//trail.catrobat', $archive_path);
  }

  public function testThrowsExceptionWhenDestinationDirectoryCannotBeCreated(): void
  {
    $source_dir = $this->temp_dir.'source_blocked'.DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($source_dir);
    file_put_contents($source_dir.'code.xml', '<program></program>');

    // Create a regular file where a directory is supposed to be created
    $conflict_file = $this->temp_dir.'not_a_dir';
    file_put_contents($conflict_file, 'block');

    $impossible_dest = $conflict_file.DIRECTORY_SEPARATOR.'sub_dir';

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Failed to create destination directory');
    $this->catrobat_file_compressor->compress($source_dir, $impossible_dest, 'fail');
  }
}
