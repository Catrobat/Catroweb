<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands;

use App\Storage\FileHelper;
use App\System\Commands\Maintenance\CleanCompressedProjectsCommand;
use App\System\Testing\DataFixtures\DataBaseUtils;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[CoversClass(CleanCompressedProjectsCommand::class)]
class ClearCompressedProjectsTest extends KernelTestCase
{
  private CommandTester $command_tester;

  private string $compressed_projects_dir;

  /**
   * @throws \Exception
   */
  #[\Override]
  protected function setUp(): void
  {
    $kernel = static::createKernel();
    $application = new Application($kernel);
    $command = $application->find('catrobat:clean:compressed');
    $this->command_tester = new CommandTester($command);
    $container = static::getContainer();
    $compressed_dir_param = $container->getParameter('catrobat.file.storage.dir');
    \assert(\is_string($compressed_dir_param));
    $this->compressed_projects_dir = $compressed_dir_param;

    // create dir if not exists
    if (!file_exists($this->compressed_projects_dir)) {
      mkdir($this->compressed_projects_dir);
    }

    $this->clearCompressedProjectsDir();
  }

  public function testClearExtractedProjectsShouldRemoveAllUnusedData(): void
  {
    $this->generateUnusedData();

    $return = $this->command_tester->execute([]);
    $this->assertEquals(0, $return);

    // check if directory is empty
    $this->assertEmpty(array_diff(scandir($this->compressed_projects_dir), ['.', '..', '.gitignore']),
      'Not all files in log directory got deleted.');
  }

  public function testClearExtractedProjectsShouldRemoveAllData(): void
  {
    $this->generateUnusedData();

    $return = $this->command_tester->execute([]);
    $this->assertEquals(0, $return);

    // check if directory is empty
    $this->assertEmpty(array_diff(scandir($this->compressed_projects_dir), ['.', '..', '.gitignore']),
      'Not all files in log directory got deleted.');

    DataBaseUtils::databaseRollback();
  }

  public function testThrowsExceptionWhenCompressedPathIsEmpty(): void
  {
    $parameterBag = $this->createStub(ParameterBagInterface::class);
    $parameterBag->method('get')->willReturn('');

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Invalid compressed project storage path given');
    new CleanCompressedProjectsCommand($parameterBag);
  }

  public function testNormalizesDirectoryWithoutTrailingSlashAndPreservesSiblingFiles(): void
  {
    $baseDir = sys_get_temp_dir().'/clean-compressed-test-'.bin2hex(random_bytes(4));
    $storageDir = $baseDir.'/storage';
    $siblingFile = $baseDir.'/storage_sibling.txt';
    $filesystem = new Filesystem();
    $filesystem->mkdir($storageDir);
    $filesystem->dumpFile($storageDir.'/project.catrobat', 'zip-data');
    $filesystem->dumpFile($siblingFile, 'keep-me');

    try {
      $parameterBag = $this->createStub(ParameterBagInterface::class);
      $parameterBag->method('get')->willReturnCallback(static fn (string $name): string => 'catrobat.file.storage.dir' === $name ? $storageDir : '');

      $tester = new CommandTester(new CleanCompressedProjectsCommand($parameterBag));
      $exitCode = $tester->execute([]);

      $this->assertSame(Command::SUCCESS, $exitCode);
      $this->assertFileDoesNotExist($storageDir.'/project.catrobat');
      $this->assertFileExists($siblingFile);
    } finally {
      $filesystem->remove($baseDir);
    }
  }

  public function testNonExistentStorageDirectoryReturnsSuccess(): void
  {
    $missingDir = sys_get_temp_dir().'/missing-compressed-'.bin2hex(random_bytes(4));
    $parameterBag = $this->createStub(ParameterBagInterface::class);
    $parameterBag->method('get')->willReturnCallback(static fn (string $name): string => 'catrobat.file.storage.dir' === $name ? $missingDir : '');

    $tester = new CommandTester(new CleanCompressedProjectsCommand($parameterBag));
    $this->assertSame(Command::SUCCESS, $tester->execute([]));
  }

  /**
   * @throws \Exception
   */
  private function clearCompressedProjectsDir(): void
  {
    FileHelper::emptyDirectory($this->compressed_projects_dir);
  }

  private function generateUnusedData(): void
  {
    for ($i = 0; $i < 15; ++$i) {
      touch($this->compressed_projects_dir.DIRECTORY_SEPARATOR.$i.'.catrobat');
    }
  }
}
