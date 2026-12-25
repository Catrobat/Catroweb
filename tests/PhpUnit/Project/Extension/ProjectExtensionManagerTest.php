<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\Extension;

use App\DB\Entity\Project\Project;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use App\Project\Extension\ProjectExtensionManager;
use App\System\Testing\PhpUnit\Extension\BootstrapExtension;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 *
 * Note: Uses getMockBuilder with onlyMethods([]) as a workaround to enable
 * testing of protected methods via reflection (isAnEmbroideryProject, isAMindstormsProject, isAPhiroProject).
 * The mock has no expectations and doesn't override any methods - it's just needed for the invokeMethod helper.
 */
#[CoversClass(ProjectExtensionManager::class)]
#[AllowMockObjectsWithoutExpectations]
class ProjectExtensionManagerTest extends TestCase
{
  protected ExtractedCatrobatFile $extracted_catrobat_file_with_extensions;

  protected ExtractedCatrobatFile $extracted_catrobat_file_without_extensions;

  protected MockObject&ProjectExtensionManager $object;

  #[\Override]
  protected function setUp(): void
  {
    $this->object = $this->getMockBuilder(ProjectExtensionManager::class)
      ->disableOriginalConstructor()
      ->onlyMethods([])
      ->getMock()
    ;

    $this->setUpCatrobatTestFiles();
  }

  #[Group('unit')]
  public function testAddExtensions(): void
  {
    $project = $this
      ->getMockBuilder(Project::class)
      ->onlyMethods(['removeAllExtensions'])
      ->getMock()
    ;

    $this->object = $this->getMockBuilder(ProjectExtensionManager::class)
      ->disableOriginalConstructor()
      ->onlyMethods([
        'addArduinoExtensions',
        'addPhiroExtensions',
        'addEmbroideryExtensions',
        'addMindstormsExtensions',
        'addMultiplayerExtensions',
        'getExtension',
        'saveProject',
      ])
      ->getMock()
    ;

    $project->expects($this->once())->method('removeAllExtensions');
    $this->object->expects($this->once())->method('addArduinoExtensions');
    $this->object->expects($this->once())->method('addPhiroExtensions');
    $this->object->expects($this->once())->method('addEmbroideryExtensions');
    $this->object->expects($this->once())->method('addMindstormsExtensions');
    $this->object->expects($this->once())->method('addMultiplayerExtensions');
    $this->object->expects($this->once())->method('saveProject');

    $this->object->addExtensions($this->extracted_catrobat_file_with_extensions, $project);
  }

  #[Group('unit')]
  #[DataProvider('provideIsAnEmbroideryProjectData')]
  public function testIsAnEmbroideryProject(string $code_xml, bool $expected): void
  {
    $this->assertEquals(
      $expected,
      $this->object->isAnEmbroideryProject($code_xml)
    );
  }

  public static function provideIsAnEmbroideryProjectData(): array
  {
    return [
      'invalid' => ['bla bla <brick type="NoStitchBrick" bla bla', false],
      'valid' => ['bla bla <brick type="StitchBrick"> bla bla', true],
      'running stitch only' => ['bla bla <brick type="RunningStitchBrick"> bla bla', true],
      'stop running stitch only' => ['bla bla <brick type="StopRunningStitchBrick"> bla bla', true],
      'zigzag stitch only' => ['bla bla <brick type="ZigZagStitchBrick"> bla bla', true],
      'triple stitch only' => ['bla bla <brick type="TripleStitchBrick"> bla bla', true],
      'sew up only' => ['bla bla <brick type="SewUpBrick"> bla bla', true],
      'thread color only' => ['bla bla <brick type="SetThreadColorBrick"> bla bla', true],
      'write embroidery file only' => ['bla bla <brick type="WriteEmbroideryToFileBrick"> bla bla', true],
    ];
  }

  /**
   * @throws \ReflectionException
   */
  #[Group('unit')]
  #[DataProvider('provideIsAMindstormsProjectData')]
  public function testIsAMindstormsProject(string $code_xml, bool $expected): void
  {
    $this->assertEquals(
      $expected,
      $this->object->isAMindstormsProject($code_xml)
    );
  }

  public static function provideIsAMindstormsProjectData(): array
  {
    return [
      'invalid' => ['bla bla bla bla', false],
      'valid 01' => ['"legonxt bla bla', true],
      'valid 02' => ['blaaaa "legoev3/', true],
    ];
  }

  /**
   * @throws \ReflectionException
   */
  #[Group('unit')]
  #[DataProvider('provideIsAPhiroProjectData')]
  public function testIsAPhiroProject(string $code_xml, bool $expected): void
  {
    $this->assertEquals(
      $expected,
      $this->object->isAPhiroProject($code_xml)
    );
  }

  public static function provideIsAPhiroProjectData(): array
  {
    return [
      'invalid' => ['bla bla Phiro im titel bla bla', false],
      'valid' => ['bla bla <brick type="Phiro bla bla', true],
    ];
  }

  protected function setUpCatrobatTestFiles(): void
  {
    $filesystem = new Filesystem();
    $filesystem->mirror(BootstrapExtension::$GENERATED_FIXTURES_DIR.'program_with_extensions/', BootstrapExtension::$CACHE_DIR.'program_with_extensions/');
    $filesystem->mirror(BootstrapExtension::$GENERATED_FIXTURES_DIR.'base/', BootstrapExtension::$CACHE_DIR.'base/');

    $this->extracted_catrobat_file_without_extensions = new ExtractedCatrobatFile(BootstrapExtension::$CACHE_DIR.'base/', '', '');
    $this->extracted_catrobat_file_with_extensions = new ExtractedCatrobatFile(BootstrapExtension::$CACHE_DIR.'program_with_extensions/', '', '');
  }
}
