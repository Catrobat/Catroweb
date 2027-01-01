<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands;

use App\Storage\FileHelper;
use App\System\Commands\Maintenance\CleanCompressedProjectsCommand;
use App\System\Testing\DataFixtures\DataBaseUtils;
use Doctrine\DBAL\Connection;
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
    new CleanCompressedProjectsCommand($parameterBag, $this->createStub(Connection::class));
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

      $tester = new CommandTester(new CleanCompressedProjectsCommand($parameterBag, $this->createStub(Connection::class)));
      $exitCode = $tester->execute([]);

      $this->assertSame(Command::SUCCESS, $exitCode);
      $this->assertFileDoesNotExist($storageDir.'/project.catrobat');
      $this->assertFileExists($siblingFile);
    } finally {
      $filesystem->remove($baseDir);
    }
  }

  public function testKeepsTheZipOfAProjectWithoutExtractedFiles(): void
  {
    $base_dir = sys_get_temp_dir().'/clean-compressed-test-'.bin2hex(random_bytes(4));
    $filesystem = new Filesystem();
    foreach (['extracted', 'zip-only', 'incomplete', 'orphan'] as $id) {
      $filesystem->dumpFile($base_dir.'/zip/'.$id.'.catrobat', 'zip-data');
    }
    $filesystem->dumpFile($base_dir.'/zip/zip-only.catrobat.bak', 'zip-data');
    $filesystem->dumpFile($base_dir.'/zip/running.catrobat.upload', 'zip-data');
    $filesystem->dumpFile($base_dir.'/extract/extracted/code.xml', '<program/>');
    $filesystem->dumpFile($base_dir.'/extract/incomplete/images/look.png', 'png');

    try {
      $parameter_bag = $this->createStub(ParameterBagInterface::class);
      $parameter_bag->method('get')->willReturnCallback(static fn (string $name): string => $base_dir.('catrobat.file.storage.dir' === $name ? '/zip/' : '/extract/'));
      $connection = $this->createStub(Connection::class);
      $connection->method('fetchFirstColumn')->willReturn(['extracted', 'zip-only', 'incomplete']);

      $tester = new CommandTester(new CleanCompressedProjectsCommand($parameter_bag, $connection));
      $this->assertSame(Command::SUCCESS, $tester->execute([]));

      $this->assertSame(
        ['incomplete.catrobat', 'running.catrobat.upload', 'zip-only.catrobat', 'zip-only.catrobat.bak'],
        array_values(array_diff(scandir($base_dir.'/zip') ?: [], ['.', '..'])),
      );
      $this->assertStringContainsString('Kept 3 files', $tester->getDisplay());
    } finally {
      $filesystem->remove($base_dir);
    }
  }

  public function testKeepsTheZipOfAProjectWithAnEmptyExtractedCodeXml(): void
  {
    $base_dir = sys_get_temp_dir().'/clean-compressed-test-'.bin2hex(random_bytes(4));
    $filesystem = new Filesystem();
    $filesystem->dumpFile($base_dir.'/zip/emptied.catrobat', 'zip-data');
    $filesystem->dumpFile($base_dir.'/extract/emptied/code.xml', '');

    try {
      $parameter_bag = $this->createStub(ParameterBagInterface::class);
      $parameter_bag->method('get')->willReturnCallback(static fn (string $name): string => $base_dir.('catrobat.file.storage.dir' === $name ? '/zip/' : '/extract/'));
      $connection = $this->createStub(Connection::class);
      $connection->method('fetchFirstColumn')->willReturn(['emptied']);

      $tester = new CommandTester(new CleanCompressedProjectsCommand($parameter_bag, $connection));
      $this->assertSame(Command::SUCCESS, $tester->execute([]));

      $this->assertFileExists($base_dir.'/zip/emptied.catrobat');
    } finally {
      $filesystem->remove($base_dir);
    }
  }

  public function testNonExistentStorageDirectoryReturnsSuccess(): void
  {
    $missingDir = sys_get_temp_dir().'/missing-compressed-'.bin2hex(random_bytes(4));
    $parameterBag = $this->createStub(ParameterBagInterface::class);
    $parameterBag->method('get')->willReturnCallback(static fn (string $name): string => 'catrobat.file.storage.dir' === $name ? $missingDir : '');

    $tester = new CommandTester(new CleanCompressedProjectsCommand($parameterBag, $this->createStub(Connection::class)));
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
