<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\CatrobatFile;

use App\Project\CatrobatFile\CatrobatFileExtractor;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use App\Project\CatrobatFile\ExtractedFileRepository;
use App\System\Testing\PhpUnit\Extension\BootstrapExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[CoversClass(ExtractedFileRepository::class)]
class ExtractedFileRepositoryTest extends TestCase
{
  private string $base_dir;

  private Filesystem $filesystem;

  #[\Override]
  protected function setUp(): void
  {
    $this->base_dir = sys_get_temp_dir().'/extracted-file-repository-test-'.bin2hex(random_bytes(4)).'/';
    $this->filesystem = new Filesystem();
    $this->filesystem->mirror(BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/', $this->base_dir.'extract/project/');
    $this->filesystem->mkdir($this->base_dir.'storage/');
  }

  #[\Override]
  protected function tearDown(): void
  {
    $this->filesystem->remove($this->base_dir);
  }

  public function testSavesTheChangedCodeXml(): void
  {
    $extracted_file = new ExtractedCatrobatFile($this->base_dir.'extract/project/', '/webpath', 'hash');
    $extracted_file->setDescription('new description');

    $this->createRepository()->saveProjectExtractedFile($extracted_file);

    $xml = simplexml_load_file($this->base_dir.'extract/project/code.xml');
    $this->assertNotFalse($xml);
    $this->assertSame('new description', (string) $xml->header?->description);
  }

  public function testAFailedSaveLeavesCodeXmlUnchanged(): void
  {
    $code_xml = $this->base_dir.'extract/project/code.xml';
    $before = file_get_contents($code_xml);
    $extracted_file = new ExtractedCatrobatFile($this->base_dir.'extract/project/', '/webpath', 'hash');
    // U+FFFE is not allowed in XML: it can be written, but not read back
    $extracted_file->setDescription("new\u{FFFE}description");

    try {
      $this->createRepository()->saveProjectExtractedFile($extracted_file);
      $this->fail('Expected the save to be refused');
    } catch (\Exception $e) {
      $this->assertSame("Can't serialize code.xml file", $e->getMessage());
    }

    $this->assertSame($before, file_get_contents($code_xml));
  }

  private function createRepository(): ExtractedFileRepository
  {
    $parameter_bag = $this->createStub(ParameterBagInterface::class);
    $parameter_bag->method('get')->willReturnCallback(
      fn (string $name): string => $this->base_dir.('catrobat.file.extract.dir' === $name ? 'extract/' : 'storage/')
    );

    return new ExtractedFileRepository(
      $parameter_bag,
      $this->createStub(CatrobatFileExtractor::class),
      $this->createStub(LoggerInterface::class),
      new RequestStack(),
    );
  }
}
