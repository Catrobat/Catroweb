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

  public function testKeepsEverythingInAValidExampleArchive(): void
  {
    $looks = ['look.png', 'photo.JPG', 'paint.jpeg', 'anim.gif', 'sprite.webp', 'old.bmp', 'vector.svg', 'no extension'];
    $sounds = ['tone.wav', 'song.mp3', 'wind.mpga', 'voice.m4a', 'MUS-drum.midi', 'clip.OGG', 'recording', 'Aufnahme', 'Crow.bin', 'voice.webm',
      // imported names with a dot but no extension
      'X2Download.com - Jumpscare Sound Effect (128 kbps)', 'Sonic 4 Remix Vs. Dr_#0. Eggman Boss',
      'flute-trill (online-audio-converter.com)', 'ssstik.io_obra',
    ];
    $entries = [
      'permissions.txt',
      'screenshot.png',
      'manual_screenshot.png',
      'automatic_screenshot.png',
      'Scene 1/screenshot.png',
      'Scene 1/manual_screenshot.png',
      'Scene 1/automatic_screenshot.png',
      ...array_map(static fn (string $name): string => 'Scene 1/images/'.$name, $looks),
      ...array_map(static fn (string $name): string => 'Scene 1/sounds/'.$name, $sounds),
    ];

    $project_dir = $this->sanitizeExampleArchive(['Scene 1'], [...$looks, ...$sounds], $entries);

    foreach (['code.xml', ...$entries] as $entry) {
      Assert::assertFileExists($project_dir.$entry);
    }
  }

  public function testKeepsTheFilesOfScenesWithSpecialCharactersInTheirName(): void
  {
    // Catroid stores each scene in a folder with the encoded name (FileMetaDataExtractor.encodeSpecialCharsForFileSystem)
    $folders = ['Menu', 'Level 1%3A Start', '100%25', 'Who%3F Me%7CYou%2A', 'a%5Cb', 'a%2Fb', '%2E', '%2E%2E'];
    $entries = [];
    foreach ($folders as $folder) {
      array_push($entries, $folder.'/screenshot.png', $folder.'/images/look.png', $folder.'/sounds/tone.wav');
    }

    $project_dir = $this->sanitizeExampleArchive(['Menu', 'Level 1: Start', '100%', 'Who? Me|You*', 'a\b', 'a/b', '.', '..'], ['look.png', 'tone.wav'], $entries);

    foreach ($entries as $entry) {
      Assert::assertFileExists($project_dir.$entry);
    }
  }

  public function testStillRemovesWhatDoesNotBelongToAnEncodedSceneFolder(): void
  {
    $entries = [
      'Level 1%3A Start/images/rogue.png',
      'Level 1%3A Start/extra/look.png',
      // not the encoded name of any scene: encoded twice, or the name of another scene
      'Level 1%253A Start/images/look.png',
      'Level 2%3A End/images/look.png',
    ];

    $project_dir = $this->sanitizeExampleArchive(['Level 1: Start'], ['look.png'], ['Level 1%3A Start/images/look.png', ...$entries]);

    Assert::assertFileExists($project_dir.'Level 1%3A Start/images/look.png');
    foreach ($entries as $entry) {
      Assert::assertFileDoesNotExist($project_dir.$entry);
    }
  }

  public function testRemovesScreenshotNamesOutsideTheRootAndSceneDirectories(): void
  {
    $entries = [
      'screenshot.png.php',
      'evil_screenshot.png',
      'manual_screenshot.png.html',
      'automatic_screenshot.png.exe',
      'images/screenshot.png',
      'extra/screenshot.png',
      'Scene 1/my_screenshot.png',
      'Scene 1/images/manual_screenshot.png',
      'Scene 1/extra/automatic_screenshot.png',
      'screenshot.png.d/payload.php',
      // a directory that carries an exact screenshot name
      'Scene 1/screenshot.png/payload.php',
    ];

    $project_dir = $this->sanitizeExampleArchive(['Scene 1'], [], $entries);

    foreach ($entries as $entry) {
      Assert::assertFileDoesNotExist($project_dir.$entry);
    }

    Assert::assertDirectoryDoesNotExist($project_dir.'extra');
    Assert::assertDirectoryDoesNotExist($project_dir.'screenshot.png.d');
    Assert::assertDirectoryDoesNotExist($project_dir.'Scene 1/screenshot.png');
    Assert::assertDirectoryExists($project_dir.'Scene 1');
  }

  public function testRemovesReferencedFilesWithADisallowedExtension(): void
  {
    $looks = ['look.php', 'page.html', 'script.js', 'app.apk', '.htaccess', 'tone.wav', 'look.png.php'];
    $sounds = ['run.exe', 'shell.sh', 'markup.xml', 'vector.svg', 'song.mp3.phtml'];
    $entries = [
      ...array_map(static fn (string $name): string => 'Scene 1/images/'.$name, $looks),
      ...array_map(static fn (string $name): string => 'Scene 1/sounds/'.$name, $sounds),
    ];

    $project_dir = $this->sanitizeExampleArchive(['Scene 1'], [...$looks, ...$sounds], $entries);

    foreach ($entries as $entry) {
      Assert::assertFileDoesNotExist($project_dir.$entry);
    }
  }

  public function testKeepsNoFileOnlyBecauseItIsNamedLikeADirectory(): void
  {
    $entries = ['images', 'sounds', 'payload.php', 'Scene 1/payload.php'];

    // Scene names come from code.xml, so a file must never pass as a scene directory
    $project_dir = $this->sanitizeExampleArchive(['Scene 1', 'payload.php', 'Scene 1/payload.php'], [], $entries);

    foreach ($entries as $entry) {
      Assert::assertFileDoesNotExist($project_dir.$entry);
    }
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

  /**
   * Packs a .catrobat archive, extracts it and runs the sanitizer on the result.
   *
   * @param list<string> $scenes     scene names listed in code.xml
   * @param list<string> $referenced file names listed in code.xml
   * @param list<string> $entries    archive entries besides code.xml
   *
   * @return string the extracted project directory
   */
  private function sanitizeExampleArchive(array $scenes, array $referenced, array $entries): string
  {
    $scene_xml = implode('', array_map(static fn (string $name): string => '<scene><name>'.$name.'</name></scene>', $scenes));
    $file_xml = implode('', array_map(static fn (string $name): string => '<fileName>'.$name.'</fileName>', $referenced));
    $code_xml = '<program><header><programName>Example</programName></header>'
      .'<scenes>'.$scene_xml.'</scenes><objectList><object>'.$file_xml.'</object></objectList></program>';

    $archive = $this->temp_dir.'example.catrobat';
    $zip = new \ZipArchive();
    Assert::assertTrue($zip->open($archive, \ZipArchive::CREATE));
    $zip->addFromString('code.xml', $code_xml);
    foreach ($entries as $entry) {
      $zip->addFromString($entry, 'data');
    }

    Assert::assertTrue($zip->close());

    $project_dir = $this->temp_dir.'example'.DIRECTORY_SEPARATOR;
    Assert::assertTrue($zip->open($archive));
    Assert::assertTrue($zip->extractTo($project_dir));
    $zip->close();

    $sanitizer = new CatrobatFileSanitizer($this->createStub(TextSanitizer::class));
    $sanitizer->sanitize(new ExtractedCatrobatFile($project_dir, 'resources/extract/example/', 'example'));

    return $project_dir;
  }
}
