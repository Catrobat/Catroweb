<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\CatrobatFile;

use App\Moderation\TextSanitizer;
use App\Project\CatrobatFile\CatrobatFileSanitizer;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[CoversClass(CatrobatFileSanitizer::class)]
class CatrobatFileSanitizerTest extends TestCase
{
  private string $temp_dir;

  private Filesystem $filesystem;

  #[\Override]
  protected function setUp(): void
  {
    $this->filesystem = new Filesystem();
    $this->temp_dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'catrobat_sanitizer_test_'.bin2hex(random_bytes(6)).DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($this->temp_dir);
  }

  #[\Override]
  protected function tearDown(): void
  {
    if ($this->filesystem->exists($this->temp_dir)) {
      $this->filesystem->remove($this->temp_dir);
    }
  }

  public function testSanitizesProjectTextMetadata(): void
  {
    $project_dir = $this->temp_dir.'test_project'.DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($project_dir);

    $code_xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes" ?>
<program>
  <header>
    <catrobatLanguageVersion>0.99</catrobatLanguageVersion>
    <programName>Bad Name</programName>
    <description>Bad Description</description>
    <notesAndCredits>Bad Credits</notesAndCredits>
  </header>
</program>
XML;
    file_put_contents($project_dir.'code.xml', $code_xml);

    $text_sanitizer = $this->createMock(TextSanitizer::class);
    $text_sanitizer->expects(self::exactly(3))
      ->method('sanitize')
      ->willReturnCallback(fn (string $input): string => 'Clean '.$input)
    ;

    $extracted_file = new ExtractedCatrobatFile($project_dir, 'resources/extract/test_project/', 'test_project');
    $sanitizer = new CatrobatFileSanitizer($text_sanitizer);

    $sanitizer->sanitize($extracted_file);

    Assert::assertSame('Clean Bad Name', $extracted_file->getName());
    Assert::assertSame('Clean Bad Description', $extracted_file->getDescription());
    Assert::assertSame('Clean Bad Credits', $extracted_file->getNotesAndCredits());
  }

  public function testPreservesValidProjectFilesAndScreenshots(): void
  {
    $project_dir = $this->temp_dir.'standard_project'.DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($project_dir);

    $code_xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes" ?>
<program>
  <header>
    <catrobatLanguageVersion>0.99</catrobatLanguageVersion>
    <programName>Standard</programName>
    <description>Desc</description>
    <notesAndCredits>Credits</notesAndCredits>
  </header>
</program>
XML;
    file_put_contents($project_dir.'code.xml', $code_xml);
    file_put_contents($project_dir.'permissions.txt', 'ACCESS_FINE_LOCATION');
    file_put_contents($project_dir.'screenshot.png', 'png_data');
    file_put_contents($project_dir.'manual_screenshot.png', 'png_data');
    file_put_contents($project_dir.'automatic_screenshot.png', 'png_data');

    $text_sanitizer = $this->createStub(TextSanitizer::class);
    $extracted_file = new ExtractedCatrobatFile($project_dir, 'resources/extract/standard_project/', 'standard_project');
    $sanitizer = new CatrobatFileSanitizer($text_sanitizer);

    $sanitizer->sanitize($extracted_file);

    Assert::assertFileExists($project_dir.'code.xml');
    Assert::assertFileExists($project_dir.'permissions.txt');
    Assert::assertFileExists($project_dir.'screenshot.png');
    Assert::assertFileExists($project_dir.'manual_screenshot.png');
    Assert::assertFileExists($project_dir.'automatic_screenshot.png');
  }

  public function testPreservesValidMediaWhoseFilenameContainsRootDirectoryName(): void
  {
    // Directory is intentionally named 'app' to test substring collision
    $project_dir = $this->temp_dir.'app'.DIRECTORY_SEPARATOR;
    $images_dir = $project_dir.'images'.DIRECTORY_SEPARATOR;
    $sounds_dir = $project_dir.'sounds'.DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir([$images_dir, $sounds_dir]);

    $code_xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes" ?>
<program>
  <header>
    <catrobatLanguageVersion>0.99</catrobatLanguageVersion>
    <programName>App Test</programName>
    <description></description>
    <notesAndCredits></notesAndCredits>
  </header>
  <objectList>
    <object>
      <lookList>
        <look>
          <fileName>apple.png</fileName>
        </look>
      </lookList>
      <soundList>
        <sound>
          <fileName>app_sound.mp3</fileName>
        </sound>
      </soundList>
    </object>
  </objectList>
</program>
XML;
    file_put_contents($project_dir.'code.xml', $code_xml);
    file_put_contents($images_dir.'apple.png', 'apple_image_data');
    file_put_contents($sounds_dir.'app_sound.mp3', 'app_sound_data');

    $text_sanitizer = $this->createStub(TextSanitizer::class);
    $extracted_file = new ExtractedCatrobatFile($project_dir, 'resources/extract/app/', 'app');
    $sanitizer = new CatrobatFileSanitizer($text_sanitizer);

    $sanitizer->sanitize($extracted_file);

    // Both files must be preserved and not deleted due to substring replacement of 'app'
    Assert::assertFileExists($images_dir.'apple.png');
    Assert::assertFileExists($sounds_dir.'app_sound.mp3');
  }

  public function testRemovesUnreferencedFilesAndUnauthorizedDirectories(): void
  {
    $project_dir = $this->temp_dir.'dirty_project'.DIRECTORY_SEPARATOR;
    $images_dir = $project_dir.'images'.DIRECTORY_SEPARATOR;
    $sounds_dir = $project_dir.'sounds'.DIRECTORY_SEPARATOR;
    $extra_dir = $project_dir.'unauthorized_dir'.DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir([$images_dir, $sounds_dir, $extra_dir]);

    $code_xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes" ?>
<program>
  <header>
    <catrobatLanguageVersion>0.99</catrobatLanguageVersion>
    <programName>Dirty</programName>
    <description></description>
    <notesAndCredits></notesAndCredits>
  </header>
  <objectList>
    <object>
      <lookList>
        <look>
          <fileName>valid.png</fileName>
        </look>
      </lookList>
    </object>
  </objectList>
</program>
XML;
    file_put_contents($project_dir.'code.xml', $code_xml);
    file_put_contents($images_dir.'valid.png', 'valid_data');
    file_put_contents($images_dir.'unmentioned.png', 'unmentioned_image_data');
    file_put_contents($sounds_dir.'unmentioned.mp3', 'unmentioned_sound_data');
    file_put_contents($project_dir.'malicious.php', '<?php echo "hack";');
    file_put_contents($extra_dir.'rogue.txt', 'rogue_data');

    $text_sanitizer = $this->createStub(TextSanitizer::class);
    $extracted_file = new ExtractedCatrobatFile($project_dir, 'resources/extract/dirty_project/', 'dirty_project');
    $sanitizer = new CatrobatFileSanitizer($text_sanitizer);

    $sanitizer->sanitize($extracted_file);

    Assert::assertFileExists($images_dir.'valid.png');
    Assert::assertFileDoesNotExist($images_dir.'unmentioned.png');
    Assert::assertFileDoesNotExist($sounds_dir.'unmentioned.mp3');
    Assert::assertFileDoesNotExist($project_dir.'malicious.php');
    Assert::assertDirectoryDoesNotExist($extra_dir);
  }

  public function testPreservesScenesAndSceneMediaMentionedInXml(): void
  {
    $project_dir = $this->temp_dir.'scenes_project'.DIRECTORY_SEPARATOR;
    $scene_images_dir = $project_dir.'scene1'.DIRECTORY_SEPARATOR.'images'.DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($scene_images_dir);

    $code_xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes" ?>
<program>
  <header>
    <catrobatLanguageVersion>0.99</catrobatLanguageVersion>
    <programName>Scenes</programName>
    <description></description>
    <notesAndCredits></notesAndCredits>
  </header>
  <scenes>
    <scene>
      <name>scene1</name>
    </scene>
  </scenes>
  <objectList>
    <object>
      <lookList>
        <look>
          <fileName>scene_look.png</fileName>
        </look>
      </lookList>
    </object>
  </objectList>
</program>
XML;
    file_put_contents($project_dir.'code.xml', $code_xml);
    file_put_contents($scene_images_dir.'scene_look.png', 'scene_look_data');
    file_put_contents($scene_images_dir.'rogue_look.png', 'rogue_look_data');

    $text_sanitizer = $this->createStub(TextSanitizer::class);
    $extracted_file = new ExtractedCatrobatFile($project_dir, 'resources/extract/scenes_project/', 'scenes_project');
    $sanitizer = new CatrobatFileSanitizer($text_sanitizer);

    $sanitizer->sanitize($extracted_file);

    Assert::assertDirectoryExists($project_dir.'scene1');
    Assert::assertFileExists($scene_images_dir.'scene_look.png');
    Assert::assertFileDoesNotExist($scene_images_dir.'rogue_look.png');
  }

  public function testGetRelativePathResolvesSeparatorsAndEdgeCases(): void
  {
    $text_sanitizer = $this->createStub(TextSanitizer::class);
    $sanitizer = new CatrobatFileSanitizer($text_sanitizer);

    $reflection = new \ReflectionClass(CatrobatFileSanitizer::class);
    $root_prop = $reflection->getProperty('extracted_file_root_path');
    $root_prop->setValue($sanitizer, 'C:/temp/catrobat/extract_hash/');

    $method = $reflection->getMethod('getRelativePath');

    // Windows backslash path
    $win_path = str_replace('/', '\\', 'C:/temp/catrobat/extract_hash/images/apple.png');
    Assert::assertSame('/images/apple.png', $method->invoke($sanitizer, $win_path));

    // Web path
    $web_path = '/resources/extract/extract_hash/images/apple.png';
    Assert::assertSame('/images/apple.png', $method->invoke($sanitizer, $web_path));

    // Null and empty
    Assert::assertSame('', $method->invoke($sanitizer, null));
    Assert::assertSame('', $method->invoke($sanitizer, ''));

    // Already relative
    Assert::assertSame('/images/apple.png', $method->invoke($sanitizer, '/images/apple.png'));
    Assert::assertSame('/images/apple.png', $method->invoke($sanitizer, 'images/apple.png'));
  }
}
