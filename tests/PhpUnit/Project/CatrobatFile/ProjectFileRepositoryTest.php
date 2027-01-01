<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\CatrobatFile;

use App\Project\CatrobatFile\CatrobatFileCompressor;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use App\Project\CatrobatFile\ProjectFileRepository;
use App\Storage\FileHelper;
use App\System\Testing\PhpUnit\Extension\BootstrapExtension;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\File\File;

/**
 * @internal
 */
#[CoversClass(ProjectFileRepository::class)]
class ProjectFileRepositoryTest extends TestCase
{
  private string $storage_dir;

  private string $extract_dir;

  private ProjectFileRepository $program_file_repository;

  #[\Override]
  protected function setUp(): void
  {
    $this->storage_dir = BootstrapExtension::$CACHE_DIR.'zip/';
    $this->extract_dir = BootstrapExtension::$CACHE_DIR.'extract/';
    $filesystem = new Filesystem();
    $filesystem->mkdir($this->storage_dir);
    $filesystem->mkdir($this->extract_dir);
    $filesystem->mkdir($this->storage_dir.'tmp/');

    $this->program_file_repository = new ProjectFileRepository($this->storage_dir, $this->extract_dir, new CatrobatFileCompressor());
  }

  /**
   * @throws \Exception
   */
  #[\Override]
  protected function tearDown(): void
  {
    FileHelper::removeDirectory($this->storage_dir);
  }

  public function testThrowsAnExceptionIfDirectoryIsNotFound(): void
  {
    $this->expectException(\Exception::class);
    $file_compressor = new CatrobatFileCompressor();
    $this->program_file_repository = new ProjectFileRepository(__DIR__.'/invalid_directory/', $this->extract_dir, $file_compressor);
  }

  public function testThrowsAnExceptionIfDirectoryIsNotFound2(): void
  {
    $this->expectException(\Exception::class);
    $file_compressor = new CatrobatFileCompressor();
    $this->program_file_repository = new ProjectFileRepository($this->storage_dir, __DIR__.'/invalid_directory/', $file_compressor);
  }

  public function testStoresAFileToTheGivenDirectory(): void
  {
    $file_name = BootstrapExtension::$FIXTURES_DIR.'test.catrobat';
    $id = 'test';
    $file = new File($file_name);

    $this->program_file_repository->saveProjectZipFile($file, $id);

    $finder = new Finder();
    Assert::assertEquals(1, $finder->files()->in($this->storage_dir)->count());
  }

  public function testAPublishedZipReplacesTheOldOne(): void
  {
    $file = new File(BootstrapExtension::$FIXTURES_DIR.'test.catrobat');
    file_put_contents($this->storage_dir.'test.catrobat', 'old zip');

    $staged_path = $this->program_file_repository->stageProjectZipFile($file);
    Assert::assertStringEqualsFile($this->storage_dir.'test.catrobat', 'old zip');

    $this->program_file_repository->publishStagedZipFile($staged_path, 'test');
    Assert::assertFileEquals($file->getPathname(), $this->storage_dir.'test.catrobat');
    Assert::assertFileDoesNotExist($staged_path);
  }

  public function testSavesAGivenProgramDirectory(): void
  {
    $extracted_program = new ExtractedCatrobatFile(BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/', '/webpath', 'hash');
    $id = 'test';

    $this->program_file_repository->zipProject($extracted_program->getPath(), $id);

    $finder = new Finder();
    Assert::assertEquals(1, $finder->files()->in($this->storage_dir)->count());
  }

  public function testReturnsTheFile(): void
  {
    $file_name = BootstrapExtension::$FIXTURES_DIR.'test.catrobat';
    $id = 'test';
    $file = new File($file_name);

    $this->program_file_repository->saveProjectZipFile($file, $id);

    $original_md5_sum = md5_file($file->getRealPath());
    $returned_file = $this->program_file_repository->getProjectZipFile($id);
    $returned_file_md5_sum = md5_file($returned_file->getRealPath());

    Assert::assertEquals($returned_file_md5_sum, $original_md5_sum);
  }

  public function testAZipThatCannotBeCopiedCompletelyLeavesNoPartialCopy(): void
  {
    if (!is_file('/proc/self/status')) {
      $this->markTestSkipped('Needs the proc file system.');
    }

    try {
      // The file reports a size of 0, so the copy counts as incomplete, like on a full disk.
      $this->program_file_repository->stageProjectZipFile(new File('/proc/self/status'));
      $this->fail('An incomplete copy was accepted');
    } catch (IOException) {
      Assert::assertSame([], glob($this->storage_dir.'*.upload'));
    }
  }
}
