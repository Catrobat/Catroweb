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

  public function testCountsTheBytesAnEntryReallyInflatesToNotTheDeclaredSize(): void
  {
    $catrobat_file = $this->createCatrobatFile(['code.xml' => self::CODE_XML, 'images/big.png' => str_repeat("\0", 64 * 1024)]);
    $this->declareUncompressedSize($catrobat_file, 'images/big.png', 10);
    $zip = new \ZipArchive();
    $zip->open($catrobat_file);
    self::assertSame(10, $zip->statName('images/big.png')['size'] ?? null);
    $zip->close();
    $extract_dir = sys_get_temp_dir().'/catrobat_extract_'.bin2hex(random_bytes(4)).'/';
    mkdir($extract_dir);
    try {
      new CatrobatFileExtractor($extract_dir, '/webpath', new NullLogger(), 16 * 1024)->extract(new File($catrobat_file));
      self::fail('The archive was extracted');
    } catch (InvalidCatrobatFileException $exception) {
      self::assertSame('errors.file.too_large_unpacked', $exception->getMessage());
      self::assertSame('Uncompressed size exceeds limit', $exception->getDebugMessage());
      self::assertSame([], array_diff((array) scandir($extract_dir), ['.', '..']));
    } finally {
      unlink($catrobat_file);
      rmdir($extract_dir);
    }
  }

  /**
   * Patches the uncompressed size field in the local file header and in the central directory.
   */
  private function declareUncompressedSize(string $zip_file, string $entry_name, int $size): void
  {
    $zip = (string) file_get_contents($zip_file);
    $packed = pack('V', $size);
    foreach ([["PK\x03\x04", 22, 30], ["PK\x01\x02", 24, 46]] as [$signature, $size_offset, $name_offset]) {
      $offset = -1;
      while (false !== ($offset = strpos($zip, $signature, $offset + 1))) {
        if (substr($zip, $offset + $name_offset, strlen($entry_name)) === $entry_name) {
          $zip = substr_replace($zip, $packed, $offset + $size_offset, 4);
        }
      }
    }

    file_put_contents($zip_file, $zip);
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
