<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands;

use App\DB\Entity\Project\Project;
use App\Moderation\TextSanitizer;
use App\Project\CatrobatFile\CatrobatFileExtractor;
use App\Project\CatrobatFile\CatrobatFileSanitizer;
use App\Project\ProjectDeduplicationService;
use App\System\Commands\Maintenance\RepairSceneFilesCommand;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[CoversClass(RepairSceneFilesCommand::class)]
class RepairSceneFilesCommandTest extends TestCase
{
  private string $root;

  private Filesystem $filesystem;

  #[\Override]
  protected function setUp(): void
  {
    $this->filesystem = new Filesystem();
    $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'catroweb_repair_scenes_'.bin2hex(random_bytes(6));
    $this->filesystem->mkdir([$this->root.'/programs', $this->root.'/extract']);
  }

  #[\Override]
  protected function tearDown(): void
  {
    $this->filesystem->remove($this->root);
  }

  public function testRestoresTheFilesOfAnEncodedSceneFolderFromTheZip(): void
  {
    $this->makeProject('broken', ['Menu', 'Level 1: Start'], ['Menu/images/a.png', 'Level 1%3A Start/images/a.png', 'Level 1%3A Start/sounds/b.wav'], false);
    mkdir($this->root.'/extract/broken/Menu/images', 0o777, true);
    file_put_contents($this->root.'/extract/broken/Menu/images/a.png', 'data');

    $dedup = $this->createMock(ProjectDeduplicationService::class);
    $dedup->expects(self::once())->method('removeProjectMappings')->with('broken');
    $dedup->expects(self::once())->method('deduplicateProject')->with(
      self::isInstanceOf(Project::class),
      self::callback(static fn (string $path): bool => is_file($path.'Level 1%3A Start/images/a.png') && is_file($path.'Level 1%3A Start/sounds/b.wav')),
    );

    $tester = $this->tester(['broken'], $dedup);
    $this->assertSame(Command::SUCCESS, $tester->execute([]));

    $this->assertFileExists($this->root.'/extract/broken/Level 1%3A Start/images/a.png');
    $this->assertFileExists($this->root.'/extract/broken/Level 1%3A Start/sounds/b.wav');
    $this->assertFileExists($this->root.'/extract/broken/Menu/images/a.png');
    $this->assertFileExists($this->root.'/programs/broken.catrobat');
    $this->assertSame([], glob($this->root.'/extract/broken.old-*'));
    $this->assertStringContainsString('Repaired 1 project(s), 0 skipped, 0 failed.', $tester->getDisplay());

    // the folder exists now: a second run has nothing to do
    $again = $this->tester(['broken'], $this->createStub(ProjectDeduplicationService::class));
    $this->assertSame(Command::SUCCESS, $again->execute([]));
    $this->assertStringContainsString('Repaired 0 project(s)', $again->getDisplay());
  }

  public function testDryRunChangesNothing(): void
  {
    $this->makeProject('broken', ['Level 1: Start'], ['Level 1%3A Start/images/a.png'], false);

    $dedup = $this->createMock(ProjectDeduplicationService::class);
    $dedup->expects(self::never())->method('deduplicateProject');

    $tester = $this->tester(['broken'], $dedup);
    $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));

    $this->assertDirectoryDoesNotExist($this->root.'/extract/broken/Level 1%3A Start');
    $this->assertStringContainsString('broken: would repair', $tester->getDisplay());
  }

  public function testLeavesProjectsAlone(): void
  {
    // without special characters, with the folder already extracted, and without a zip (the cleanup was faster)
    $this->makeProject('plain', ['Menu'], ['Menu/images/a.png'], true);
    $this->makeProject('fine', ['A: B'], ['A%3A B/images/a.png'], true);
    $this->makeProject('gone', ['A: B'], ['A%3A B/images/a.png'], false);
    unlink($this->root.'/programs/gone.catrobat');

    $dedup = $this->createMock(ProjectDeduplicationService::class);
    $dedup->expects(self::never())->method('removeProjectMappings');

    $tester = $this->tester(['plain', 'fine', 'gone'], $dedup);
    $this->assertSame(Command::SUCCESS, $tester->execute([]));
    $this->assertStringContainsString('Repaired 0 project(s)', $tester->getDisplay());
  }

  public function testKeepsTheExtractedCodeXmlOfTheProject(): void
  {
    $this->makeProject('broken', ['Level 1: Start'], ['Level 1%3A Start/images/a.png'], false);
    // what the upload changed (cleaned texts, licence, remix links) is only in the extracted file
    $uploaded = '<program><header><programName>P</programName><description>cleaned</description></header><scenes><scene><name>Level 1: Start</name></scene></scenes>'
      .'<objectList><object><fileName>a.png</fileName></object></objectList></program>';
    file_put_contents($this->root.'/extract/broken/code.xml', $uploaded);

    $dedup = $this->createStub(ProjectDeduplicationService::class);
    $tester = $this->tester(['broken'], $dedup);
    $this->assertSame(Command::SUCCESS, $tester->execute([]));

    $this->assertFileExists($this->root.'/extract/broken/Level 1%3A Start/images/a.png');
    $this->assertStringEqualsFile($this->root.'/extract/broken/code.xml', $uploaded);
  }

  public function testFindsSceneFoldersInAZipWithAWrapperFolder(): void
  {
    $this->makeProject('wrapped', ['Level 1: Start'], ['Level 1%3A Start/images/a.png', 'Level 1%3A Start/sounds/b.wav'], false, 'Wrapper/');

    $dedup = $this->createMock(ProjectDeduplicationService::class);
    $dedup->expects(self::once())->method('deduplicateProject')->with(
      self::isInstanceOf(Project::class),
      self::callback(static fn (string $path): bool => is_file($path.'Level 1%3A Start/images/a.png') && is_file($path.'code.xml') && !is_dir($path.'Wrapper')),
    );

    $tester = $this->tester(['wrapped'], $dedup);
    $this->assertSame(Command::SUCCESS, $tester->execute([]));

    $this->assertFileExists($this->root.'/extract/wrapped/Level 1%3A Start/images/a.png');
    $this->assertFileExists($this->root.'/extract/wrapped/Level 1%3A Start/sounds/b.wav');
    $this->assertDirectoryDoesNotExist($this->root.'/extract/wrapped/Wrapper');
    $this->assertStringContainsString('Repaired 1 project(s)', $tester->getDisplay());
  }

  public function testSkipsAProjectWhoseZipChangedMeanwhile(): void
  {
    $this->makeProject('broken', ['A: B'], ['A%3A B/images/a.png'], false);
    file_put_contents($this->root.'/extract/broken/marker', 'old');

    $dedup = $this->createStub(ProjectDeduplicationService::class);
    // a new upload replaces the zip while the files are being repaired
    $dedup->method('deduplicateProject')->willReturnCallback(function (): void {
      file_put_contents($this->root.'/programs/broken.catrobat', 'a newer upload');
    });

    $tester = $this->tester(['broken'], $dedup);
    $this->assertSame(Command::SUCCESS, $tester->execute([]));

    $this->assertFileExists($this->root.'/extract/broken/marker');
    $this->assertDirectoryDoesNotExist($this->root.'/extract/broken/A%3A B');
    $this->assertSame([], glob($this->root.'/extract/broken.old-*'));
    $this->assertStringContainsString('broken: skipped, its zip changed meanwhile', $tester->getDisplay());
    $this->assertStringContainsString('Repaired 0 project(s), 1 skipped, 0 failed.', $tester->getDisplay());
  }

  public function testAFailedRepairKeepsTheExtractedFiles(): void
  {
    $this->makeProject('broken', ['A: B'], ['A%3A B/images/a.png'], false);
    file_put_contents($this->root.'/extract/broken/marker', 'old');

    $dedup = $this->createStub(ProjectDeduplicationService::class);
    $dedup->method('deduplicateProject')->willThrowException(new \RuntimeException('store is full'));

    $tester = $this->tester(['broken'], $dedup);
    $this->assertSame(Command::FAILURE, $tester->execute([]));

    $this->assertFileExists($this->root.'/extract/broken/marker');
    $this->assertDirectoryDoesNotExist($this->root.'/extract/broken/A%3A B');
    $this->assertStringContainsString('store is full', $tester->getDisplay());
  }

  /**
   * @param list<string> $scenes  scene names in code.xml
   * @param list<string> $entries image and sound files in the zip, each in the folder of its scene
   * @param bool         $extract whether the extracted files already have them
   * @param string       $wrapper folder (with a trailing slash) that holds all files in the zip, as some apps make it
   */
  private function makeProject(string $id, array $scenes, array $entries, bool $extract, string $wrapper = ''): void
  {
    $files = array_map(static fn (string $entry): string => basename($entry), $entries);
    $code_xml = '<program><header><programName>P</programName></header><scenes>'
      .implode('', array_map(static fn (string $name): string => '<scene><name>'.$name.'</name></scene>', $scenes))
      .'</scenes><objectList><object>'
      .implode('', array_map(static fn (string $file): string => '<fileName>'.$file.'</fileName>', $files))
      .'</object></objectList></program>';

    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($this->root.'/programs/'.$id.'.catrobat', \ZipArchive::CREATE));
    $zip->addFromString($wrapper.'code.xml', $code_xml);
    foreach ($entries as $entry) {
      $zip->addFromString($wrapper.$entry, 'data');
    }

    $this->assertTrue($zip->close());

    mkdir($this->root.'/extract/'.$id, 0o777, true);
    file_put_contents($this->root.'/extract/'.$id.'/code.xml', $code_xml);
    if ($extract) {
      foreach ($entries as $entry) {
        is_dir(dirname($this->root.'/extract/'.$id.'/'.$entry)) || mkdir(dirname($this->root.'/extract/'.$id.'/'.$entry), 0o777, true);
        file_put_contents($this->root.'/extract/'.$id.'/'.$entry, 'data');
      }
    }
  }

  /**
   * @param list<string> $project_ids
   */
  private function tester(array $project_ids, ProjectDeduplicationService $dedup): CommandTester
  {
    $connection = $this->createStub(Connection::class);
    $connection->method('fetchFirstColumn')->willReturn($project_ids);
    $connection->method('transactional')->willReturnCallback(static fn (callable $callback): mixed => $callback($connection));

    $entity_manager = $this->createStub(EntityManagerInterface::class);
    $entity_manager->method('find')->willReturn(new Project());

    $extractor = new CatrobatFileExtractor($this->root.'/extract/', 'extract/', new NullLogger());

    return new CommandTester(new RepairSceneFilesCommand(
      $connection,
      $entity_manager,
      $extractor,
      new CatrobatFileSanitizer($this->createStub(TextSanitizer::class)),
      $dedup,
      $this->root.'/programs/',
      $this->root.'/extract/',
    ));
  }
}
