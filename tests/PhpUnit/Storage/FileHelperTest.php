<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Storage;

use App\Storage\FileHelper;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[CoversClass(FileHelper::class)]
class FileHelperTest extends TestCase
{
  private Filesystem $filesystem;

  private string $temp_dir;

  #[\Override]
  protected function setUp(): void
  {
    $this->filesystem = new Filesystem();
    $this->temp_dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'catroweb_filehelper_test_'.bin2hex(random_bytes(6)).DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($this->temp_dir);
  }

  #[\Override]
  protected function tearDown(): void
  {
    if ($this->filesystem->exists($this->temp_dir)) {
      $this->filesystem->remove($this->temp_dir);
    }
  }

  public function testVerifyDirectoryExistsThrowsOnNullOrNonExistent(): void
  {
    $this->expectException(\Exception::class);
    FileHelper::verifyDirectoryExists($this->temp_dir.'non_existent');
  }

  public function testVerifyDirectoryExistsSucceedsOnValidDir(): void
  {
    self::expectNotToPerformAssertions();
    FileHelper::verifyDirectoryExists($this->temp_dir);
  }

  public function testEnsureDirectoryExistsCreatesDirectory(): void
  {
    $new_dir = $this->temp_dir.'nested'.DIRECTORY_SEPARATOR.'folder';
    FileHelper::ensureDirectoryExists($new_dir);

    Assert::assertDirectoryExists($new_dir);
  }

  public function testCopyDirectoryCopiesFilesAndSubdirectories(): void
  {
    $src = $this->temp_dir.'src';
    $sub = $src.DIRECTORY_SEPARATOR.'sub';
    $this->filesystem->mkdir([$src, $sub]);

    file_put_contents($src.DIRECTORY_SEPARATOR.'file1.txt', 'hello');
    file_put_contents($sub.DIRECTORY_SEPARATOR.'file2.txt', 'world');

    $dst = $this->temp_dir.'dst';
    FileHelper::copyDirectory($src, $dst);

    Assert::assertDirectoryExists($dst);
    Assert::assertFileExists($dst.DIRECTORY_SEPARATOR.'file1.txt');
    Assert::assertFileExists($dst.DIRECTORY_SEPARATOR.'sub'.DIRECTORY_SEPARATOR.'file2.txt');
    Assert::assertSame('hello', file_get_contents($dst.DIRECTORY_SEPARATOR.'file1.txt'));
    Assert::assertSame('world', file_get_contents($dst.DIRECTORY_SEPARATOR.'sub'.DIRECTORY_SEPARATOR.'file2.txt'));
  }

  public function testCopyDirectoryHandlesExistingDestinationDirectoryWithoutWarning(): void
  {
    $src = $this->temp_dir.'src_exist';
    $dst = $this->temp_dir.'dst_exist';
    $this->filesystem->mkdir([$src, $dst]);

    file_put_contents($src.DIRECTORY_SEPARATOR.'test.txt', 'content');

    FileHelper::copyDirectory($src, $dst);

    Assert::assertFileExists($dst.DIRECTORY_SEPARATOR.'test.txt');
  }

  public function testCopyDirectoryThrowsOnNonExistentSource(): void
  {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Source directory does not exist');
    FileHelper::copyDirectory($this->temp_dir.'does_not_exist', $this->temp_dir.'dst');
  }

  public function testIsDirectoryEmptyReturnsTrueForNonExistentOrEmpty(): void
  {
    Assert::assertTrue(FileHelper::isDirectoryEmpty($this->temp_dir.'ghost_dir'));

    $empty_dir = $this->temp_dir.'empty';
    $this->filesystem->mkdir($empty_dir);
    Assert::assertTrue(FileHelper::isDirectoryEmpty($empty_dir));
  }

  public function testIsDirectoryEmptyReturnsFalseWhenFilesExist(): void
  {
    $non_empty = $this->temp_dir.'not_empty';
    $this->filesystem->mkdir($non_empty);
    file_put_contents($non_empty.DIRECTORY_SEPARATOR.'sample.txt', 'data');

    Assert::assertFalse(FileHelper::isDirectoryEmpty($non_empty));
  }

  public function testEmptyDirectoryKeepsGitignoreFilesWithoutForce(): void
  {
    $root = $this->createDirectoryWithNestedGitignore();

    FileHelper::emptyDirectory($root);

    Assert::assertFileExists($root.'.gitignore');
    Assert::assertFileExists($root.'nested'.DIRECTORY_SEPARATOR.'.gitignore');
    Assert::assertFileDoesNotExist($root.'file.txt');
    Assert::assertFileDoesNotExist($root.'nested'.DIRECTORY_SEPARATOR.'file.txt');
  }

  public function testEmptyDirectoryWithForceAlsoRemovesNestedGitignoreFiles(): void
  {
    $root = $this->createDirectoryWithNestedGitignore();

    FileHelper::emptyDirectory($root, true);

    Assert::assertTrue(FileHelper::isDirectoryEmpty($root));
  }

  public function testRemoveDirectoryWithForceRemovesNestedDirectoriesContainingGitignore(): void
  {
    $root = $this->createDirectoryWithNestedGitignore();

    FileHelper::removeDirectory($root, true);

    Assert::assertDirectoryDoesNotExist($root);
  }

  private function createDirectoryWithNestedGitignore(): string
  {
    $root = $this->temp_dir.'to_clear'.DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($root.'nested');
    foreach ([$root, $root.'nested'.DIRECTORY_SEPARATOR] as $directory) {
      file_put_contents($directory.'.gitignore', '*');
      file_put_contents($directory.'file.txt', 'data');
    }

    return $root;
  }
}
