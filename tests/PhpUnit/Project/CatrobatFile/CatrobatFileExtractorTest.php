<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\CatrobatFile;

use App\Project\CatrobatFile\CatrobatFileExtractor;
use App\Project\CatrobatFile\InvalidCatrobatFileException;
use App\System\Testing\PhpUnit\Extension\BootstrapExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\File;

/**
 * @internal
 */
#[CoversClass(CatrobatFileExtractor::class)]
class CatrobatFileExtractorTest extends TestCase
{
  private const string CODE_XML = '<program><header><programName>Test</programName><catrobatLanguageVersion>0.99</catrobatLanguageVersion><description></description><notesAndCredits></notesAndCredits><applicationVersion>1.0</applicationVersion><url></url><remixOf></remixOf><tags></tags></header><objectList></objectList></program>';

  private CatrobatFileExtractor $catrobat_file_extractor;

  #[\Override]
  protected function setUp(): void
  {
    $this->catrobat_file_extractor = new CatrobatFileExtractor(BootstrapExtension::$CACHE_DIR, '/webpath', new NullLogger());
  }

  public function testThrowsAnExceptionIfGivenAnValidExtractionDirectory(): void
  {
    $this->expectException(\Exception::class);
    $this->catrobat_file_extractor = new CatrobatFileExtractor(__DIR__.'invalid_directory/', '', new NullLogger());
  }

  /**
   * @throws \Exception
   */
  public function testExtractsAValidFile(): void
  {
    self::expectNotToPerformAssertions();
    $valid_catrobat_file = new File(BootstrapExtension::$FIXTURES_DIR.'/test.catrobat');
    $this->catrobat_file_extractor->extract($valid_catrobat_file);
  }

  /**
   * @throws \Exception
   */
  public function testThrowsAnExceptionWhileExtractingAnInvalidFile(): void
  {
    $invalid_catrobat_file = new File(BootstrapExtension::$FIXTURES_DIR.'/invalid_archive.catrobat');
    $this->expectException(InvalidCatrobatFileException::class);
    $this->catrobat_file_extractor->extract($invalid_catrobat_file);
  }

  /**
   * @throws \Exception
   */
  public function testExtractsFileWithNestedDirectory(): void
  {
    $nested_catrobat_file = $this->createNestedCatrobatFile();
    $extracted = $this->catrobat_file_extractor->extract(new File($nested_catrobat_file));
    self::assertFileExists($extracted->getPath().'code.xml');
    unlink($nested_catrobat_file);
  }

  /**
   * @throws \Exception
   */
  public function testExtractsFileNamesWithDotsInARow(): void
  {
    // Catroid keeps the names of imported files, so a look can be saved as "Loading....png".
    $catrobat_file = $this->createCatrobatFile([
      'code.xml' => self::CODE_XML,
      'images/Loading....png' => 'look',
      'sounds/Beep..mp3' => 'sound',
    ]);
    $extracted = $this->catrobat_file_extractor->extract(new File($catrobat_file));
    self::assertFileExists($extracted->getPath().'images/Loading....png');
    self::assertFileExists($extracted->getPath().'sounds/Beep..mp3');
    unlink($catrobat_file);
  }

  #[DataProvider('provideEntryNamesOutsideTheExtractDirectory')]
  public function testRejectsEntriesOutsideTheExtractDirectory(string $entry_name): void
  {
    $catrobat_file = $this->createCatrobatFile([$entry_name => 'escape']);
    try {
      $this->catrobat_file_extractor->extract(new File($catrobat_file));
      self::fail('The archive was extracted');
    } catch (InvalidCatrobatFileException $exception) {
      self::assertSame('Path traversal detected', $exception->getDebugMessage());
    } finally {
      unlink($catrobat_file);
    }
  }

  public static function provideEntryNamesOutsideTheExtractDirectory(): array
  {
    return [
      'parent directory' => ['../escape.txt'],
      'parent directory inside a path' => ['images/../../escape.txt'],
      'parent directory with backslashes' => ['images\..\..\escape.txt'],
      'absolute path' => ['/tmp/escape.txt'],
    ];
  }

  private function createNestedCatrobatFile(): string
  {
    return $this->createCatrobatFile(['ProjectName/code.xml' => self::CODE_XML]);
  }

  /**
   * @param array<string, string> $files
   */
  private function createCatrobatFile(array $files): string
  {
    $tmp_file = (string) tempnam(sys_get_temp_dir(), 'catrobat_test_').'.catrobat';
    $zip = new \ZipArchive();
    $zip->open($tmp_file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    foreach ($files as $name => $content) {
      $zip->addFromString($name, $content);
    }
    $zip->close();

    return $tmp_file;
  }
}
