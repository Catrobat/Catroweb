<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\Scratch;

use App\Project\Scratch\Converter\AssetNormalizer;
use App\Project\Scratch\Converter\Formula;
use App\Project\Scratch\Converter\ScratchConversionException;
use App\Project\Scratch\Converter\ScratchToCatrobatConverter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Converts a small offline Scratch project and checks what Pocket Code needs to load it.
 *
 * @internal
 */
#[CoversClass(ScratchToCatrobatConverter::class)]
final class ScratchToCatrobatConverterTest extends TestCase
{
  private const string FIXTURES = __DIR__.'/../../../TestData/ScratchConverter/';

  private \DOMDocument $xml;

  private \ZipArchive $zip;

  /** @var array<string, int> */
  private array $unsupported;

  #[\Override]
  protected function setUp(): void
  {
    foreach (['rsvg-convert', 'sox'] as $tool) {
      if (null === (new ExecutableFinder())->find($tool)) {
        $this->markTestSkipped($tool.' is not installed (it is in the app image).');
      }
    }

    $project = json_decode((string) file_get_contents(self::FIXTURES.'project.json'), true, 512, JSON_THROW_ON_ERROR);
    $assets = [];
    foreach ((array) glob(self::FIXTURES.'*.{svg,png,wav}', GLOB_BRACE) as $file) {
      $assets[basename((string) $file)] = (string) file_get_contents((string) $file);
    }

    $archive = tempnam(sys_get_temp_dir(), 'scratch-test');
    $metadata = ['title' => 'Fixture', 'author' => ['username' => 'tester'], 'description' => 'A test'];
    $this->unsupported = (new ScratchToCatrobatConverter(new AssetNormalizer()))->convert(42, $project, $metadata, $assets, null, (string) $archive);

    $this->zip = new \ZipArchive();
    $this->assertTrue($this->zip->open((string) $archive));
    $this->xml = new \DOMDocument();
    $code = $this->zip->getFromName('code.xml');
    if (!\is_string($code) || '' === $code) {
      $this->fail('The archive has no code.xml');
    }

    $this->assertTrue($this->xml->loadXML($code));
  }

  public function testEveryReferencePointsBackToAFullObject(): void
  {
    $this->assertGreaterThan(5, self::assertReferencesPointBack($this->xml));
  }

  public function testCreateCloneOfAnotherSpriteNamesThatSpriteLikePocketCodeWritesIt(): void
  {
    $clone_of = static fn (string $sprite): array => [
      'hat' => ['opcode' => 'event_whenflagclicked', 'topLevel' => true, 'next' => 'clone', 'inputs' => [], 'fields' => []],
      'clone' => ['opcode' => 'control_create_clone_of', 'next' => null, 'inputs' => ['CLONE_OPTION' => [1, 'menu']], 'fields' => []],
      'menu' => ['opcode' => 'control_create_clone_of_menu', 'shadow' => true, 'inputs' => [], 'fields' => ['CLONE_OPTION' => [$sprite, null]]],
    ];
    $sprite = static fn (string $name, array $blocks, array $variables = []): array => ['isStage' => false, 'name' => $name, 'variables' => $variables, 'lists' => [], 'blocks' => $blocks, 'costumes' => [], 'sounds' => []];
    $xml = self::convertProject(['targets' => [
      ['isStage' => true, 'name' => 'Stage', 'variables' => [], 'lists' => [], 'blocks' => [], 'costumes' => [], 'sounds' => []],
      $sprite('A', $clone_of('B')),
      $sprite('B', [...$clone_of('A'), 'set' => ['opcode' => 'data_setvariableto', 'topLevel' => true, 'next' => null, 'inputs' => ['VALUE' => [1, [10, '1']]], 'fields' => ['VARIABLE' => ['score', 'score']]]], ['score' => ['score', 0]]),
      $sprite('C', $clone_of('Nope')),
    ]]);
    $xpath = new \DOMXPath($xml);

    // A native clone, no request broadcast that another clone could take (#7467).
    $this->assertSame(0.0, $xpath->evaluate('count(//broadcastMessage[contains(., "clone")])'));
    // B comes later in the object list, so A's brick holds B in full and the list entry refers back to it.
    $b = '//object[@name="A"]//brick[@type="CloneBrick"]/objectToClone';
    $this->assertSame('B', $xpath->evaluate('string('.$b.'/@name)'));
    $this->assertSame('Sprite', $xpath->evaluate('string('.$b.'/@type)'));
    $this->assertSame(1.0, $xpath->evaluate('count('.$b.'/scriptList)'));
    $this->assertSame(1.0, $xpath->evaluate('count(//objectList/object[3][@reference])'));
    $this->assertSame(0.0, $xpath->evaluate('count(//object[@name="C"]//brick[@type="CloneBrick"])'));
    $this->assertStringContainsString('unknown sprite', self::text($xpath, '//object[@name="C"]//brick[@type="NoteBrick"]'));
    // B's variable is first written by its own brick, now inside A, so B's variable list refers to it there.
    $this->assertSame(1.0, $xpath->evaluate('count('.$b.'/userVariables/userVariable[@reference])'));
    // B's brick refers back to A, the object it sits in.
    $this->assertSame(1.0, $xpath->evaluate('count('.$b.'//brick[@type="CloneBrick"]/objectToClone[@reference])'));
    self::assertReferencesPointBack($xml);
  }

  public function testEveryLookAndSoundHasItsFile(): void
  {
    foreach (['look' => 'images', 'sound' => 'sounds'] as $tag => $folder) {
      foreach ($this->xml->getElementsByTagName($tag) as $element) {
        if ($element->hasAttribute('fileName')) {
          $this->assertNotFalse($this->zip->locateName('Scene/'.$folder.'/'.$element->getAttribute('fileName')));
        }
      }
    }
  }

  public function testHeaderMatchesTheScratchStage(): void
  {
    $header = fn (string $name): string => (string) $this->xml->getElementsByTagName($name)->item(0)?->textContent;
    $this->assertSame('1.14', $header('catrobatLanguageVersion'));
    $this->assertSame('480', $header('screenWidth'));
    $this->assertSame('360', $header('screenHeight'));
    $this->assertSame('Fixture', $header('programName'));
    $this->assertSame('https://scratch.mit.edu/projects/42', $header('remixOf'));
    $this->assertSame($header('remixOf'), $header('url'));
  }

  public function testABlankTitleGetsAFallbackName(): void
  {
    $xml = self::convertProject(['targets' => [
      ['isStage' => true, 'name' => 'Stage', 'variables' => [], 'lists' => [], 'blocks' => [], 'costumes' => [], 'sounds' => []],
    ]], [], "\u{00A0}\u{3000}");

    $this->assertSame('Scratch project 1', $xml->getElementsByTagName('programName')->item(0)?->textContent);
  }

  public function testScriptsAndBricksAreTranslated(): void
  {
    $types = [];
    foreach ((new \DOMXPath($this->xml))->query('//brick/@type|//script/@type') ?: [] as $attribute) {
      $types[$attribute->nodeValue] = true;
    }

    foreach (['StartScript', 'BroadcastScript', 'UserDefinedScript', 'ForeverBrick', 'MoveNStepsBrick',
      'IfThenLogicBeginBrick', 'SayBubbleBrick', 'PlaySoundBrick', 'SetLookByIndexBrick', 'SetXBrick', 'AddItemToUserListBrick',
      'UserDefinedBrick', 'ChangeYByNBrick', 'CloneBrick', 'PlaceAtBrick', 'SetSizeToBrick', 'NoteBrick'] as $type) {
      $this->assertArrayHasKey($type, $types, $type.' missing');
    }

    $this->assertSame([], $this->unsupported);
    $this->assertStringContainsString('fisheye', self::text(new \DOMXPath($this->xml), '//brick[@type="NoteBrick"]'));
  }

  public function testNegativeNumbersAreUnaryMinus(): void
  {
    foreach ($this->xml->getElementsByTagName('value') as $value) {
      $this->assertDoesNotMatchRegularExpression('/^-\d/', $value->textContent);
    }
  }

  public function testAnOperatorInsideATighterOperatorIsBracketed(): void
  {
    // (score + 1) * 2 must keep its parentheses when Pocket Code turns the tree back into text.
    $brackets = (new \DOMXPath($this->xml))->query('//*[type="OPERATOR" and value="MULT"]/leftChild[type="BRACKET"]/rightChild[value="PLUS"]');
    $this->assertNotFalse($brackets);
    $this->assertSame(1, $brackets->length);
  }

  public function testCostumesArePaddedAroundTheirRotationCenter(): void
  {
    // The SVG's viewBox starts at (-10, -10); its rotation center (0, 0) sits 10px in from the top-left of a 40x30 image.
    $looks = (new \DOMXPath($this->xml))->query('//object[@name="Ball"]/lookList/look[@name="ball"]');
    $this->assertNotFalse($looks);
    $look = $looks->item(0);
    $this->assertInstanceOf(\DOMElement::class, $look);
    $size = getimagesizefromstring((string) $this->zip->getFromName('Scene/images/'.$look->getAttribute('fileName')));
    $this->assertSame([60, 40], [$size[0] ?? 0, $size[1] ?? 0]);
  }

  public function testAHugeVectorCostumeIsRejectedBeforeRendering(): void
  {
    $this->expectException(ScratchConversionException::class);
    (new AssetNormalizer())->costumeToPng('<svg xmlns="http://www.w3.org/2000/svg" width="20000" height="20000"/>', ['dataFormat' => 'svg'], microtime(true) + 10.0);
  }

  public function testABlackAndWhiteCostumeIsNotGrayscale(): void
  {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"><rect width="4" height="4" fill="#000"/></svg>';
    $png = (new AssetNormalizer())->costumeToPng($svg, ['dataFormat' => 'svg', 'rotationCenterX' => 2, 'rotationCenterY' => 2], microtime(true) + 10.0);
    // Pocket Code (libGDX/stb_image) reads grayscale (0, 4) as alpha only; RGB, palette (pngquant) and RGBA expand to colour.
    $this->assertContains(\ord($png[25]), [2, 3, 6], 'PNG color type must not be grayscale');
  }

  public function testScratch2SvgTextUsesItsTransformInsteadOfObsoleteCoordinates(): void
  {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="40"><text x="200" y="200" transform="translate(5 0)" font-size="22">Play</text></svg>';
    $normalizer = new AssetNormalizer();
    foreach ([false, true] as $legacy) {
      $png = $normalizer->costumeToPng($svg, ['dataFormat' => 'svg', 'scratch2' => $legacy, 'rotationCenterX' => 40, 'rotationCenterY' => 20], microtime(true) + 10.0);
      $image = new \Imagick();
      $image->readImageBlob($png);
      // An empty PNG's alpha mean differs between ImageMagick versions; drawn text has alpha variation.
      $alpha_variation = $image->getImageChannelMean(\Imagick::CHANNEL_ALPHA)['standardDeviation'];
      $this->assertSame($legacy, $alpha_variation > 0, 'Only Scratch 2 ignores the obsolete text x/y coordinates.');
    }
  }

  public function testCloneCostumeSwitchesKeepDistinctCostumesWithIdenticalImages(): void
  {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"><rect width="4" height="4"/></svg>';
    $asset = md5($svg);
    $costume = ['assetId' => $asset, 'md5ext' => $asset.'.svg', 'dataFormat' => 'svg', 'rotationCenterX' => 2, 'rotationCenterY' => 2];
    $xml = self::convertBlocks([
      'clone' => ['opcode' => 'control_start_as_clone', 'topLevel' => true, 'next' => 'switch', 'inputs' => [], 'fields' => []],
      'switch' => ['opcode' => 'looks_switchcostumeto', 'next' => null, 'inputs' => ['COSTUME' => [1, 'menu']], 'fields' => []],
      'menu' => ['opcode' => 'looks_costume', 'shadow' => true, 'inputs' => [], 'fields' => ['COSTUME' => ['D1', null]]],
    ], ['costumes' => [['name' => 'U3', ...$costume], ['name' => 'D1', ...$costume]]], [$asset.'.svg' => $svg]);
    $xpath = new \DOMXPath($xml);
    $script = '//script[@type="WhenClonedScript"]';
    $this->assertSame('2', $xpath->evaluate('string('.$script.'//brick[@type="SetLookByIndexBrick"]/formulaList/formula[@category="LOOK_INDEX"]/value)'));
    $this->assertSame(0.0, $xpath->evaluate('count('.$script.'//brick[@type="SetLookBrick"])'));
    $this->assertSame(2.0, $xpath->evaluate('count(//object[@name="Sprite"]/lookList/look)'));
  }

  public function testSavedVisibleVariableMonitorsAreShownAtTheirSavedPositions(): void
  {
    $xml = self::convertBlocks([], ['variables' => ['v' => ['score', 7], 'hidden' => ['secret', 9]]], [], [
      ['id' => 'v', 'opcode' => 'data_variable', 'spriteName' => 'Sprite', 'visible' => true, 'x' => 20, 'y' => 30],
      ['id' => 'hidden', 'opcode' => 'data_variable', 'spriteName' => 'Sprite', 'visible' => false],
    ]);
    $xpath = new \DOMXPath($xml);
    $show = '//object[@name="Sprite"]//brick[@type="ShowTextColorSizeAlignmentBrick"]';
    $this->assertSame(1.0, $xpath->evaluate('count('.$show.')'));
    $this->assertSame('215', $xpath->evaluate('string('.$show.'/formulaList/formula[@category="X_POSITION"]/rightChild/value)'));
    $this->assertSame('140', $xpath->evaluate('string('.$show.'/formulaList/formula[@category="Y_POSITION"]/value)'));
    $this->assertSame(1.0, $xpath->evaluate('count('.$show.'/preceding-sibling::brick[@type="SetVariableBrick"])'));
  }

  public function testAScratch2TextLayerIsDrawnOverItsCostume(): void
  {
    $png = static function (string $color): string {
      $image = new \Imagick();
      $image->newImage(1, 1, new \ImagickPixel($color), 'png');

      return $image->getImageBlob();
    };
    $color = static function (string $png): array {
      $image = new \Imagick();
      $image->readImageBlob($png);

      return $image->getImagePixelColor(0, 0)->getColor();
    };
    $normalizer = new AssetNormalizer();

    $this->assertSame(['r' => 0, 'g' => 0, 'b' => 255, 'a' => 1], $color($normalizer->withTextLayer($png('red'), $png('blue'))));
    $this->assertSame(['r' => 255, 'g' => 0, 'b' => 0, 'a' => 1], $color($normalizer->withTextLayer($png('red'), $png('transparent'))));
  }

  public function testAnAbsurdRotationCenterDoesNotAllocateAHugeCanvas(): void
  {
    $pixel = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
    $png = (new AssetNormalizer())->costumeToPng($pixel, ['dataFormat' => 'png', 'rotationCenterX' => 50000, 'rotationCenterY' => 50000], microtime(true) + 10.0);
    $size = getimagesizefromstring($png);
    $this->assertIsArray($size);
    $this->assertLessThanOrEqual(4096, $size[0]);
    $this->assertLessThanOrEqual(4096, $size[1]);
  }

  public function testABlockThatContainsItselfIsRejected(): void
  {
    $this->expectException(ScratchConversionException::class);
    self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'loop', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'loop' => ['opcode' => 'control_forever', 'next' => null, 'inputs' => ['SUBSTACK' => [2, 'loop']], 'fields' => []],
    ]);
  }

  public function testTextStaysTextAndDoubleNotIsBracketed(): void
  {
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'say', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'say' => ['opcode' => 'looks_say', 'next' => 'if', 'inputs' => ['MESSAGE' => [1, [10, '001']]], 'fields' => []],
      'if' => ['opcode' => 'control_if', 'next' => null, 'inputs' => ['CONDITION' => [2, 'not1']], 'fields' => []],
      'not1' => ['opcode' => 'operator_not', 'inputs' => ['OPERAND' => [2, 'not2']], 'fields' => []],
      'not2' => ['opcode' => 'operator_not', 'inputs' => [], 'fields' => []],
    ]);
    $xpath = new \DOMXPath($xml);
    $this->assertSame('STRING', $xpath->evaluate('string(//brick[@type="SayBubbleBrick"]//formula/type)'));
    $this->assertSame('001', $xpath->evaluate('string(//brick[@type="SayBubbleBrick"]//formula/value)'));
    $this->assertSame(1.0, $xpath->evaluate('count(//formula[value="LOGICAL_NOT"]/rightChild[type="BRACKET"]/rightChild[value="LOGICAL_NOT"])'));
  }

  /** @param array<string, mixed> $last */
  #[DataProvider('explodingSharedReporters')]
  public function testSharedReportersThatWouldExplodeAreRejectedQuicklyAndCheaply(string $opcode, int $levels, array $last): void
  {
    $blocks = ['hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'say', 'topLevel' => true, 'inputs' => [], 'fields' => []]];
    $blocks['say'] = ['opcode' => 'looks_say', 'next' => null, 'inputs' => ['MESSAGE' => [3, 'r0', [10, '']]], 'fields' => []];
    [$a, $b] = 'operator_join' === $opcode ? ['STRING1', 'STRING2'] : ['NUM1', 'NUM2'];
    for ($i = 0; $i < $levels; ++$i) {
      $blocks['r'.$i] = ['opcode' => $opcode, 'inputs' => [$a => [3, 'r'.($i + 1), [10, '']], $b => [3, 'r'.($i + 1), [10, '']]], 'fields' => []];
    }

    $blocks['r'.$levels] = $last;

    memory_reset_peak_usage();
    $memory = memory_get_usage();
    $start = microtime(true);
    try {
      self::convertBlocks($blocks);
      $this->fail('The exploding project was converted');
    } catch (ScratchConversionException) {
    }

    $this->assertLessThan(5.0, microtime(true) - $start);
    $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $memory);
  }

  /** @return iterable<string, array{string, int, array<string, mixed>}> */
  public static function explodingSharedReporters(): iterable
  {
    // 40 blocks, each using the next one twice: 2^40 formula nodes if every use were converted in full.
    yield 'nodes' => ['operator_add', 40, ['opcode' => 'motion_xposition', 'inputs' => [], 'fields' => []]];
    // 16,384 uses of "letter 1 of x": half as many nodes as are allowed, if those that read x as text didn't count.
    yield 'text of a variable' => ['operator_join', 14, ['opcode' => 'operator_letter_of', 'inputs' => ['LETTER' => [1, [6, '1']], 'STRING' => [3, [12, 'x', 'v1'], [10, '']]], 'fields' => []]];
    // 1,024 uses of a variable with an 8 KiB name: half as much text as is allowed, if only one name counted for each.
    yield 'name of a variable' => ['operator_join', 10, ['opcode' => 'operator_letter_of', 'inputs' => ['LETTER' => [1, [6, '1']], 'STRING' => [3, [12, str_repeat('x', 8192), 'v1'], [10, '']]], 'fields' => []]];
    // 15 blocks and one 8 KiB string: few nodes, but 256 MiB of text.
    yield 'text' => ['operator_join', 15, ['opcode' => 'operator_join', 'inputs' => ['STRING1' => [1, [10, str_repeat('x', 8192)]]], 'fields' => []]];
  }

  public function testAScriptThatRunsIntoItselfIsRejected(): void
  {
    $this->expectException(ScratchConversionException::class);
    self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'a', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'a' => ['opcode' => 'motion_ifonedgebounce', 'next' => 'b', 'inputs' => [], 'fields' => []],
      'b' => ['opcode' => 'motion_ifonedgebounce', 'next' => 'a', 'inputs' => [], 'fields' => []],
    ]);
  }

  public function testChangeVariableCountsNonNumericTextAsZeroAndNotIsBracketedUnderPlus(): void
  {
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'change', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'change' => ['opcode' => 'data_changevariableby', 'next' => 'say', 'inputs' => ['VALUE' => [1, [4, '1']]], 'fields' => ['VARIABLE' => ['score', 'v1']]],
      'say' => ['opcode' => 'looks_say', 'next' => null, 'inputs' => ['MESSAGE' => [3, 'add', [10, '']]], 'fields' => []],
      'add' => ['opcode' => 'operator_add', 'inputs' => ['NUM1' => [3, 'not', [4, '']], 'NUM2' => [1, [4, '1']]], 'fields' => []],
      'not' => ['opcode' => 'operator_not', 'inputs' => [], 'fields' => []],
    ], ['variables' => ['v1' => ['score', '0']]]);
    $xpath = new \DOMXPath($xml);
    $set = '//script[receivedMessage="__scratch green flag"]//brick[@type="SetVariableBrick"]';
    $this->assertSame(0.0, $xpath->evaluate('count(//brick[@type="ChangeVariableBrick"])'));
    $this->assertSame('PLUS', $xpath->evaluate('string('.$set.'/formulaList/formula/value)'));
    $current = $set.'/formulaList/formula/leftChild[type="FUNCTION" and value="IF_THEN_ELSE"]';
    $this->assertSame('score', $xpath->evaluate('string('.$current.'/rightChild[type="USER_VARIABLE"]/value)'));
    $this->assertSame('0', $xpath->evaluate('string('.$current.'/additionalChildren/*[type="NUMBER"]/value)'));
    $is_number = $current.'/leftChild[value="EQUAL"][leftChild[type="USER_VARIABLE" and value="score"]]';
    $this->assertSame(1.0, $xpath->evaluate('count('.$is_number.'/rightChild[value="PLUS"][leftChild[value="score"]][rightChild[value="0"]])'));
    $this->assertSame(1.0, $xpath->evaluate('count(//formula[value="PLUS"]/leftChild[type="BRACKET"]/rightChild[value="LOGICAL_NOT"])'));
  }

  public function testAFieldWhosePairIsNestedOneLevelDeeperKeepsItsName(): void
  {
    // Seen in prod: fields such as LIST or VARIABLE arrive as [["name", "id"]], which used to become "Array".
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'set', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'set' => ['opcode' => 'data_setvariableto', 'next' => 'say', 'inputs' => ['VALUE' => [1, [10, '7']]], 'fields' => ['VARIABLE' => [['score', 'v1']]]],
      'say' => ['opcode' => 'looks_say', 'next' => null, 'inputs' => ['MESSAGE' => [3, 'item', [10, '']]], 'fields' => []],
      'item' => ['opcode' => 'data_itemoflist', 'inputs' => ['INDEX' => [1, [7, 'last']]], 'fields' => ['LIST' => [['names', 'l1']]]],
    ], ['variables' => ['v1' => ['score', '0']], 'lists' => ['l1' => ['names', ['a', 'b']]]]);
    $xpath = new \DOMXPath($xml);
    $this->assertSame(0.0, $xpath->evaluate('count(//*[text()="Array"])'));
    $this->assertGreaterThan(0.0, $xpath->evaluate('count(//*[type="USER_LIST" and value="names"])'));
    $this->assertGreaterThan(0.0, $xpath->evaluate('count(//brick[@type="SetVariableBrick"]//*[text()="score"])'));
  }

  public function testKeysBecomeOnScreenButtons(): void
  {
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenkeypressed', 'next' => null, 'topLevel' => true, 'inputs' => [], 'fields' => ['KEY_OPTION' => ['right arrow', null]]],
      'flag' => ['opcode' => 'event_whenflagclicked', 'next' => 'wait', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'wait' => ['opcode' => 'control_wait_until', 'next' => null, 'inputs' => ['CONDITION' => [2, 'any']], 'fields' => []],
      'any' => ['opcode' => 'sensing_keypressed', 'inputs' => ['KEY_OPTION' => [1, 'menu']], 'fields' => []],
      'menu' => ['opcode' => 'sensing_keyoptions', 'shadow' => true, 'inputs' => [], 'fields' => ['KEY_OPTION' => ['any', null]]],
    ]);
    $xpath = new \DOMXPath($xml);
    $held = '__scratch key right arrow';
    $this->assertSame(1.0, $xpath->evaluate('count(//script[@type="BroadcastScript"][receivedMessage="'.$held.'"])'));
    $this->assertSame($held, $xpath->evaluate('string(//brick[@type="WaitUntilBrick"]/formulaList/formula[@category="IF_CONDITION"][type="USER_VARIABLE"]/value)'));
    $this->assertSame(2.0, $xpath->evaluate('count(//programVariableList/userVariable)'));
    $button = '//object[@name="⌨ right arrow"]';
    $this->assertSame(1.0, $xpath->evaluate('count('.$button.'/lookList/look)'));
    $this->assertSame(1.0, $xpath->evaluate('count('.$button.'//brick[@type="SetVariableBrick"][formulaList/formula/value="LOGICAL_AND"][.//value="COLLIDES_WITH_FINGER"])'));
    $this->assertSame(1.0, $xpath->evaluate('count('.$button.'//script[@type="WhenScript"]/brickList/brick[@type="BroadcastBrick"][broadcastMessage="'.$held.'"])'));
    $this->assertSame(1.0, $xpath->evaluate('count('.$button.'//brick[@type="RepeatUntilBrick"]//brick[@type="BroadcastBrick"][broadcastMessage="'.$held.'"])'));
    $this->assertSame(1.0, $xpath->evaluate('count('.$button.'//script[receivedMessage="__scratch init sprites"]//brick[@type="HideBrick"])'));
    $toggle = '//object[@name="⌨ Controls"]';
    $this->assertSame(1.0, $xpath->evaluate('count('.$toggle.'//script[@type="WhenScript"]//brick[@type="BroadcastBrick"][broadcastMessage="__scratch controls toggled"])'));
    $this->assertSame(1.0, $xpath->evaluate('count('.$button.'//script[receivedMessage="__scratch controls toggled"]//elseBranchBricks/brick[@type="HideBrick"])'));
  }

  public function testWasdKeysGetTheirOwnButtonsWithoutArrows(): void
  {
    $hat = static fn (string $key): array => ['opcode' => 'event_whenkeypressed', 'next' => null, 'topLevel' => true, 'inputs' => [], 'fields' => ['KEY_OPTION' => [$key, null]]];
    $xml = self::convertBlocks(['w' => $hat('w'), 'zero' => $hat('0'), 'up' => $hat('up arrow'), 's' => $hat('s')], ['name' => '⌨ s']);
    $xpath = new \DOMXPath($xml);
    $this->assertSame(1.0, $xpath->evaluate('count(//object[@name="⌨ 0"])'));
    $this->assertSame(1.0, $xpath->evaluate('count(//object[@name="⌨ up arrow"]//script[@type="WhenScript"]//broadcastMessage[.="__scratch key w"])'));
    $this->assertSame(0.0, $xpath->evaluate('count(//object[@name="⌨ w"])'));
    $this->assertSame(1.0, $xpath->evaluate('count(//object[@name="⌨ s 2"])')); // the project's own "⌨ s" keeps its name
  }

  public function testSwitchingToAMissingNameNeedsNoNameList(): void
  {
    $switch = static fn (string $opcode, string $input, string $menu, string $value, ?string $next): array => ['opcode' => $opcode, 'next' => $next, 'inputs' => [$input => [1, $menu]], 'fields' => []];
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'a', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'a' => $switch('looks_switchbackdropto', 'BACKDROP', 'am', '', 'b'),
      'am' => ['opcode' => 'looks_backdrops', 'shadow' => true, 'inputs' => [], 'fields' => ['BACKDROP' => ['TITLE SCREEN', null]]],
      'b' => $switch('looks_switchcostumeto', 'COSTUME', 'bm', '', null),
      'bm' => ['opcode' => 'looks_costume', 'shadow' => true, 'inputs' => [], 'fields' => ['COSTUME' => ['2', null]]],
    ]);
    $xpath = new \DOMXPath($xml);
    $this->assertSame(0.0, $xpath->evaluate('count(//*[type="FUNCTION" and value="INDEX_OF_ITEM"])'));
    $this->assertSame('OBJECT_BACKGROUND_NUMBER', $xpath->evaluate('string(//brick[@type="SetBackgroundByIndexBrick"]/formulaList/formula/value)'));
    $this->assertSame(1.0, $xpath->evaluate('count(//brick[@type="SetLookByIndexBrick"])'));
  }

  public function testBroadcastsMatchIgnoringCase(): void
  {
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'send', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'send' => ['opcode' => 'event_broadcast', 'next' => null, 'inputs' => ['BROADCAST_INPUT' => [1, [11, 'start project', 'b1']]], 'fields' => []],
      'get' => ['opcode' => 'event_whenbroadcastreceived', 'next' => null, 'topLevel' => true, 'inputs' => [], 'fields' => ['BROADCAST_OPTION' => ['Start Project', 'b1']]],
    ]);
    $xpath = new \DOMXPath($xml);
    $received = self::text($xpath, '//script[@type="BroadcastScript"][brickList[not(*)]]/receivedMessage');
    $this->assertSame('start project', strtolower($received));
    $this->assertSame(1.0, $xpath->evaluate('count(//brick[@type="BroadcastBrick"][broadcastMessage="'.$received.'"])'));
  }

  public function testTouchingRenamedSpriteUsesConvertedObjectName(): void
  {
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'wait', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'wait' => ['opcode' => 'control_wait_until', 'next' => null, 'inputs' => ['CONDITION' => [2, 'touch']], 'fields' => []],
      'touch' => ['opcode' => 'sensing_touchingobject', 'inputs' => ['TOUCHINGOBJECTMENU' => [1, 'menu']], 'fields' => []],
      'menu' => ['opcode' => 'sensing_touchingobjectmenu', 'shadow' => true, 'inputs' => [], 'fields' => ['TOUCHINGOBJECTMENU' => ['Background', null]]],
    ], ['name' => 'Background']);
    $xpath = new \DOMXPath($xml);
    $name = $xpath->evaluate('string(//object[scriptList/script/brickList/brick[@type="WaitUntilBrick"]]/@name)');
    $this->assertNotSame('', $name);
    $this->assertNotSame('Background', $name);
    $this->assertSame($name, $xpath->evaluate('string(//brick[@type="WaitUntilBrick"]/formulaList/formula/value)'));
  }

  public function testTouchingTheMouseRemembersTheLastTouch(): void
  {
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'wait', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'wait' => ['opcode' => 'control_wait_until', 'next' => null, 'inputs' => ['CONDITION' => [2, 'touch']], 'fields' => []],
      'touch' => ['opcode' => 'sensing_touchingobject', 'inputs' => ['TOUCHINGOBJECTMENU' => [1, 'menu']], 'fields' => []],
      'menu' => ['opcode' => 'sensing_touchingobjectmenu', 'shadow' => true, 'inputs' => [], 'fields' => ['TOUCHINGOBJECTMENU' => ['_mouse_', null]]],
    ]);
    $xpath = new \DOMXPath($xml);
    $condition = '//brick[@type="WaitUntilBrick"]/formulaList/formula[value="LOGICAL_OR"]';
    $this->assertSame('COLLIDES_WITH_FINGER', $xpath->evaluate('string('.$condition.'/leftChild/value)'));
    $this->assertSame('__scratch finger on me', $xpath->evaluate('string('.$condition.'/rightChild[value="EQUAL"]/leftChild[type="USER_VARIABLE"]/value)'));
    // Updated only while the screen is touched, by the sprite and by each of its clones.
    $remember = '//brick[@type="IfThenLogicBeginBrick"][formulaList/formula/value="FINGER_TOUCHED"]//brick[@type="SetVariableBrick"][formulaList/formula[value="IF_THEN_ELSE"]/leftChild/value="COLLIDES_WITH_FINGER"]';
    $this->assertSame(1.0, $xpath->evaluate('count(//script[@type="StartScript"]'.$remember.')'));
    $this->assertSame(1.0, $xpath->evaluate('count(//script[@type="WhenClonedScript"]'.$remember.')'));
  }

  #[DataProvider('valuesAsScratchWritesThem')]
  public function testLettersAndLengthAreThoseScratchReads(float|string $x, string $written): void
  {
    $sum = ['opcode' => 'operator_add', 'inputs' => ['NUM1' => [3, 'x', [4, '']], 'NUM2' => [1, [4, '0']]], 'fields' => []];
    foreach (\is_float($x) ? ['x', 'sum'] : ['x'] as $value) {
      $xml = self::convertBlocks([
        'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'length', 'topLevel' => true, 'inputs' => [], 'fields' => []],
        'length' => ['opcode' => 'looks_say', 'next' => 'letter', 'inputs' => ['MESSAGE' => [3, 'length_of', [10, '']]], 'fields' => []],
        'length_of' => ['opcode' => 'operator_length', 'inputs' => ['STRING' => [3, $value, [10, '']]], 'fields' => []],
        'letter' => ['opcode' => 'looks_say', 'next' => null, 'inputs' => ['MESSAGE' => [3, 'letter_of', [10, '']]], 'fields' => []],
        'letter_of' => ['opcode' => 'operator_letter_of', 'inputs' => ['LETTER' => [1, [6, '3']], 'STRING' => [3, $value, [10, '']]], 'fields' => []],
        'x' => ['opcode' => 'data_variable', 'inputs' => [], 'fields' => ['VARIABLE' => ['x', 'v1']]],
        'sum' => $sum,
      ], ['variables' => ['v1' => ['x', 0]]]);
      $say = '//brick[@type="SayBubbleBrick"]/formulaList/formula';
      $this->assertSame((float) \strlen($written), self::valueOf(self::formula($xml, $say, 0), $x, []), "length of {$value}");
      $this->assertSame($written[2] ?? '', self::valueOf(self::formula($xml, $say, 1), $x, []), "letter 3 of {$value}");
    }
  }

  /** @return iterable<string, array{float|string, string}> */
  public static function valuesAsScratchWritesThem(): iterable
  {
    yield 'whole number' => [42.0, '42'];
    yield 'negative number' => [-3.0, '-3'];
    yield 'fraction' => [10.5, '10.5'];
    yield 'word' => ['hello', 'hello'];
    yield 'text that ends in a zero' => ['2.50', '2.50'];
    yield 'text that looks like a double' => ['42.0', '42.0'];
    yield 'nothing' => ['', ''];
  }

  public function testTheFirstLetterOfANumberIsNeverEmpty(): void
  {
    $letter = self::firstLetterOf(['opcode' => 'data_variable', 'inputs' => [], 'fields' => ['VARIABLE' => ['x', 'v1']]]);
    foreach ([10_000_000.0, 12_345_678.0] as $number) { // LENGTH is 8, but Java writes 1.0E7 and 1.2345678E7
      $this->assertSame('1', self::valueOf($letter, $number, []));
    }

    $this->assertSame('N', self::valueOf($letter, NAN, []));
  }

  public function testNamesOfCostumesAndBackdropsAreReadAsTheyAre(): void
  {
    foreach (['OBJECT_LOOK_NAME', 'OBJECT_BACKGROUND_NAME'] as $sensor) {
      $name = Formula::sensor($sensor);
      $this->assertSame($name, $name->asText()); // JOIN would make "2.5" of "2.50"
    }
  }

  public function testManyCallsWithManyInputsNeedLittleMemory(): void
  {
    $ids = array_map(static fn (int $i): string => 'id'.$i, range(1, 500));
    $blocks = [
      'def' => ['opcode' => 'procedures_definition', 'next' => 'c0', 'topLevel' => true, 'inputs' => ['custom_block' => [1, 'proto']], 'fields' => []],
      'proto' => ['opcode' => 'procedures_prototype', 'shadow' => true, 'inputs' => [], 'fields' => [], 'mutation' => ['proccode' => 'f', 'argumentids' => json_encode($ids), 'argumentnames' => '[]', 'warp' => 'false']],
    ];
    for ($i = 0; $i < 500; ++$i) {
      $blocks['c'.$i] = ['opcode' => 'procedures_call', 'next' => 'c'.($i + 1), 'inputs' => [], 'fields' => [], 'mutation' => ['proccode' => 'f']];
    }

    memory_reset_peak_usage();
    $memory = memory_get_usage();
    self::convertBlocks($blocks);
    $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $memory);
  }

  public function testACustomBlockThatReadsLettersGetsANumberAsText(): void
  {
    $define = static fn (string $name, string $input, string $first): array => [
      $name => ['opcode' => 'procedures_definition', 'next' => $first, 'topLevel' => true, 'inputs' => ['custom_block' => [1, $name.' prototype']], 'fields' => []],
      $name.' prototype' => ['opcode' => 'procedures_prototype', 'shadow' => true, 'inputs' => [], 'fields' => [], 'mutation' => ['proccode' => $name.' %s', 'argumentids' => '["id"]', 'argumentnames' => '["'.$input.'"]', 'warp' => 'false']],
      $input => ['opcode' => 'argument_reporter_string_number', 'inputs' => [], 'fields' => ['VALUE' => [$input, null]]],
    ];
    $call = static fn (string $name, string $value, ?string $next = null): array => ['opcode' => 'procedures_call', 'next' => $next, 'inputs' => ['id' => [3, $value, [10, '']]], 'fields' => [], 'mutation' => ['proccode' => $name.' %s']];
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'write x', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'write x' => $call('write', 'x', 'move x'),
      'move x' => $call('move', 'x'),
      'x' => ['opcode' => 'data_variable', 'inputs' => [], 'fields' => ['VARIABLE' => ['x', 'v1']]],
      ...$define('write', 'text', 'pass on'), // reads no letters itself
      'pass on' => $call('spell', 'text'),
      ...$define('spell', 'word', 'say'),
      'say' => ['opcode' => 'looks_say', 'next' => 'again', 'inputs' => ['MESSAGE' => [3, 'letter', [10, '']]], 'fields' => []],
      'letter' => ['opcode' => 'operator_letter_of', 'inputs' => ['LETTER' => [1, [6, '1']], 'STRING' => [3, 'word', [10, '']]], 'fields' => []],
      'again' => $call('spell', 'word'), // calls itself
      ...$define('move', 'word', 'walk'), // an input of the same name, but no letters are read
      'walk' => ['opcode' => 'motion_movesteps', 'next' => null, 'inputs' => ['STEPS' => [3, 'word', [4, '']]], 'fields' => []],
    ], ['variables' => ['v1' => ['x', 0]]]);

    $calls = '//brick[@type="UserDefinedBrick"][isCallingBrick="true"]/formulaList/formula';
    $write = self::formula($xml, '//script[receivedMessage="__scratch green flag"]'.$calls, 0);
    $this->assertSame('42', self::valueOf($write, 42.0, []));
    $this->assertSame('2.50', self::valueOf($write, '2.50', []));
    foreach ([10_000_000.0, 12_345_678.0, 12_345_670.0, -12_345_678.0] as $number) {
      $this->assertSame($number, (float) self::valueOf($write, $number, []), 'the block can still calculate with it');
    }

    $move = self::formula($xml, '//script[receivedMessage="__scratch green flag"]'.$calls, 1);
    $this->assertSame('USER_VARIABLE', self::child($move, 'type')?->textContent, 'a number stays a number elsewhere');
    // Inside, the input is used as it is.
    $inside = '//script[@type="UserDefinedScript"]'.$calls;
    foreach ([self::formula($xml, $inside, 0), self::formula($xml, $inside, 1), self::formula($xml, '//formula[value="LETTER"]/rightChild', 0)] as $input) {
      $this->assertSame('USER_DEFINED_BRICK_INPUT', self::child($input, 'type')?->textContent);
    }
  }

  public function testMusicBlocksBecomeMusicBricks(): void
  {
    $menu = static fn (string $opcode, string $field, string $value): array => ['opcode' => $opcode, 'shadow' => true, 'inputs' => [], 'fields' => [$field => [$value, null]]];
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'inst', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'inst' => ['opcode' => 'music_setInstrument', 'next' => 'note', 'inputs' => ['INSTRUMENT' => [1, 'im']], 'fields' => []],
      'im' => $menu('music_menu_INSTRUMENT', 'INSTRUMENT', '3'),
      'note' => ['opcode' => 'music_playNoteForBeats', 'next' => 'drum', 'inputs' => ['NOTE' => [1, 'nm'], 'BEATS' => [1, [4, '0.5']]], 'fields' => []],
      'nm' => $menu('note', 'NOTE', '60'),
      'drum' => ['opcode' => 'music_playDrumForBeats', 'next' => null, 'inputs' => ['DRUM' => [1, 'dm'], 'BEATS' => [1, [4, '0.25']]], 'fields' => []],
      'dm' => $menu('music_menu_DRUM', 'DRUM', '18'),
    ]);
    $xpath = new \DOMXPath($xml);
    $this->assertSame('ORGAN', $xpath->evaluate('string(//brick[@type="SetInstrumentBrick"]/instrumentSelection)'));
    $this->assertSame('60', $xpath->evaluate('string(//brick[@type="PlayNoteForBeatsBrick"]/formulaList/formula[@category="NOTE_TO_PLAY"]/value)'));
    $this->assertSame('OPEN_CUICA', $xpath->evaluate('string(//brick[@type="PlayDrumForBeatsBrick"]/drumSelection)'));
  }

  /** Scratch rounds the number and wraps it around; text that is no number counts as 0. */
  public function testADrumOrInstrumentPickedByAValueIsTheOneScratchPlays(): void
  {
    $choices = [
      'music_playDrumForBeats' => ['1' => 'SNARE_DRUM', '2.5' => 'SIDE_STICK', '18' => 'OPEN_CUICA', '19' => 'SNARE_DRUM', '0' => 'OPEN_CUICA', '-1' => 'VIBRASLAP', 'abc' => 'OPEN_CUICA'],
      'music_setInstrument' => ['1' => 'PIANO', '3' => 'ORGAN', '21' => 'SYNTH_PAD', '22' => 'PIANO', '0' => 'SYNTH_PAD'],
    ];
    foreach ($choices as $opcode => $picks) {
      $xpath = new \DOMXPath(self::convertPickingX($opcode));
      $call = ($xpath->query('//script[@type="BroadcastScript"]/brickList/brick[@type="UserDefinedBrick"]') ?: null)?->item(0);
      $this->assertInstanceOf(\DOMElement::class, $call);
      foreach ($picks as $value => $name) {
        $this->assertSame([$name], self::soundsPlayed($xpath, $call, (string) $value, []), $opcode.' '.$value);
      }
    }
  }

  public function testADrumOrInstrumentPickedByAValueIsWorkedOutOnce(): void
  {
    $random = ['opcode' => 'operator_random', 'inputs' => ['FROM' => [1, [4, '1']], 'TO' => [1, [4, '3']]], 'fields' => []];
    foreach (['music_playDrumForBeats', 'music_setInstrument'] as $opcode) {
      $xpath = new \DOMXPath(self::convertPickingX($opcode, ['x' => $random]));
      $this->assertSame(1.0, $xpath->evaluate('count(//*[type="FUNCTION" and value="RAND"])'), $opcode);
    }
  }

  public function testALoopNeedsNoPauseWhenItWaitsForAPickedDrum(): void
  {
    // An instrument change takes no time, so its loop still waits for the next frame.
    foreach (['music_playDrumForBeats' => 0.0, 'music_setInstrument' => 1.0] as $opcode => $pauses) {
      $xpath = new \DOMXPath(self::convertPickingX($opcode, [
        'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'loop', 'topLevel' => true, 'inputs' => [], 'fields' => []],
        'loop' => ['opcode' => 'control_forever', 'next' => null, 'inputs' => ['SUBSTACK' => [2, 'pick']], 'fields' => []],
      ]));
      $this->assertSame($pauses, $xpath->evaluate('count(//script[@type="BroadcastScript"]//loopBricks/brick[last()][@type="WaitBrick"])'), $opcode);
    }
  }

  public function testHelperNamesStayClearOfTheProjectsOwnNames(): void
  {
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'ask', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'ask' => ['opcode' => 'sensing_askandwait', 'next' => 'send', 'inputs' => ['QUESTION' => [1, [10, '?']]], 'fields' => []],
      'send' => ['opcode' => 'event_broadcast', 'next' => null, 'inputs' => ['BROADCAST_INPUT' => [1, [11, '__scratch init sprites', 'b2']]], 'fields' => []],
      'own' => ['opcode' => 'event_whenbroadcastreceived', 'next' => null, 'topLevel' => true, 'inputs' => [], 'fields' => ['BROADCAST_OPTION' => ['__scratch GREEN FLAG', 'b1']]],
    ], ['variables' => ['v1' => ['__scratch answer', 0]], 'lists' => ['l1' => ['__scratch answer 2', []]]]);
    $xpath = new \DOMXPath($xml);
    $this->assertSame('__scratch green flag 2', $xpath->evaluate('string(//script[@type="StartScript"]//brick[@type="BroadcastBrick"]/broadcastMessage)'));
    $this->assertSame('__scratch init sprites 2', $xpath->evaluate('string(//script[@type="StartScript"]//brick[@type="BroadcastWaitBrick"]/broadcastMessage)'));
    $this->assertSame('__scratch answer 3', $xpath->evaluate('string(//brick[@type="AskBrick"]/userVariable//name)'));
    $this->assertSame(1.0, $xpath->evaluate('count(//script[receivedMessage="__scratch GREEN FLAG"])'));
  }

  public function testCostumeNumbersWrapInConstantTime(): void
  {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="2" height="2"/>';
    $costume = static fn (string $name): array => ['name' => $name, 'md5ext' => 'a.svg', 'assetId' => 'a', 'dataFormat' => 'svg'];
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'switch', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'switch' => ['opcode' => 'looks_switchcostumeto', 'next' => null, 'inputs' => ['COSTUME' => [3, 'x', 'menu']], 'fields' => []],
      'menu' => ['opcode' => 'looks_costume', 'shadow' => true, 'inputs' => [], 'fields' => ['COSTUME' => ['a', null]]],
      'x' => ['opcode' => 'data_variable', 'inputs' => [], 'fields' => ['VARIABLE' => ['x', 'v1']]],
    ], ['variables' => ['v1' => ['x', 0]], 'costumes' => [$costume('a'), $costume('b'), $costume('c')]], ['a.svg' => $svg]);
    $xpath = new \DOMXPath($xml);
    $this->assertSame(0.0, $xpath->evaluate('count(//*[type="FUNCTION" and value="MOD"])'));
    $wrapped = ($xpath->query('//brick[@type="SetLookByIndexBrick"]/formulaList/formula/additionalChildren/*') ?: null)?->item(0);
    $this->assertInstanceOf(\DOMElement::class, $wrapped);

    // Scratch: costume 0 of 3 is costume 3, -1 is 2, 4 is 1.
    foreach ([[0.0, 3.0], [-1.0, 2.0], [4.0, 1.0], [2.6, 3.0]] as [$x, $expected]) {
      $this->assertSame($expected, self::evaluate($wrapped, $x));
    }

    // Huge values lose precision in doubles, but there is no loop left to stall on.
    foreach ([-1e20, 1e20, -PHP_FLOAT_MAX] as $x) {
      $this->assertTrue(is_finite(self::evaluate($wrapped, $x)));
    }
  }

  /** Scratch looks for a sound of that name first, then takes the value as a number, cut off and wrapped around. */
  public function testASoundPickedByAValueIsTheOneScratchPlays(): void
  {
    $seconds = ['pop' => '0.5', 'Meow' => '1', 'drum' => '1.5', '2nd' => '2'];
    $picks = [
      'Meow' => 'Meow', '1' => 'pop', '4' => '2nd', '5' => 'pop', '0' => '2nd', '-1' => 'drum', '2.7' => 'Meow', '1000' => '2nd',
      'meow' => null, 'purr' => null, '' => null,
    ];
    foreach (['sound_play', 'sound_playuntildone'] as $opcode) {
      $xpath = new \DOMXPath(self::convertPlayingX($opcode, array_keys($seconds)));
      $call = ($xpath->query('//script[@type="BroadcastScript"]/brickList/brick[@type="UserDefinedBrick"]') ?: null)?->item(0);
      $this->assertInstanceOf(\DOMElement::class, $call);
      foreach ($picks as $value => $name) {
        $expected = null === $name ? [] : ('sound_play' === $opcode ? [$name] : [$name, $seconds[$name].' s']);
        $this->assertSame($expected, self::soundsPlayed($xpath, $call, (string) $value, array_keys($seconds)), $opcode.' '.$value);
      }
    }
  }

  public function testALoopNeedsNoPauseWhenItWaitsForAPickedSound(): void
  {
    foreach (['sound_play' => 1.0, 'sound_playuntildone' => 0.0] as $opcode => $pauses) {
      $xpath = new \DOMXPath(self::convertPlayingX($opcode, ['a', 'b'], [
        'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'loop', 'topLevel' => true, 'inputs' => [], 'fields' => []],
        'loop' => ['opcode' => 'control_forever', 'next' => null, 'inputs' => ['SUBSTACK' => [2, 'play']], 'fields' => []],
      ]));
      $this->assertSame($pauses, $xpath->evaluate('count(//script[@type="BroadcastScript"]//loopBricks/brick[last()][@type="WaitBrick"])'), $opcode);
    }
  }

  public function testASoundPickedByAValueIsWorkedOutOnce(): void
  {
    $random = ['opcode' => 'operator_random', 'inputs' => ['FROM' => [1, [4, '1']], 'TO' => [1, [4, '3']]], 'fields' => []];
    $xpath = new \DOMXPath(self::convertPlayingX('sound_play', ['a', 'b', 'c'], ['x' => $random]));
    $this->assertSame(1.0, $xpath->evaluate('count(//*[type="FUNCTION" and value="RAND"])'));
  }

  public function testCustomBlocksForSoundsStayClearOfTheProjectsOwn(): void
  {
    $xpath = new \DOMXPath(self::convertPlayingX('sound_play', ['a', 'b'], [
      'def' => ['opcode' => 'procedures_definition', 'next' => null, 'topLevel' => true, 'inputs' => ['custom_block' => [1, 'proto']], 'fields' => []],
      'proto' => ['opcode' => 'procedures_prototype', 'shadow' => true, 'inputs' => [], 'fields' => [], 'mutation' => [
        'proccode' => 'play sound %s', 'argumentids' => '["id1"]', 'argumentnames' => '["which"]', 'warp' => 'false',
      ]],
    ]));
    $call = '//script[@type="BroadcastScript"]//brick[@type="UserDefinedBrick"]';
    $this->assertSame('2', self::text($xpath, $call.'//userDefinedBrickLabel[last()]/label'));
    $id = self::text($xpath, $call.'/userDefinedBrickID');
    $this->assertSame(1.0, $xpath->evaluate('count(//userDefinedBrickList/brick[userDefinedBrickID="'.$id.'"])'));
    $this->assertSame(1.0, $xpath->evaluate('count(//script[@type="UserDefinedScript"][userDefinedBrickID="'.$id.'"])'));
  }

  public function testSoundsThatDoNotExistBecomeNotes(): void
  {
    $menu = ['opcode' => 'sound_sounds_menu', 'shadow' => true, 'inputs' => [], 'fields' => ['SOUND_MENU' => ['gone', null]]];
    foreach (['play missing sound "gone"' => [['pop'], ['x' => $menu]], 'play missing sound ""' => [[], []]] as $note => [$names, $blocks]) {
      $xpath = new \DOMXPath(self::convertPlayingX('sound_play', $names, $blocks));
      $this->assertSame('[Scratch] '.$note, self::text($xpath, '//brick[@type="NoteBrick"]/formulaList/formula/value'));
      $this->assertSame(0.0, $xpath->evaluate('count(//brick[@type="UserDefinedBrick"])'));
    }
  }

  /**
   * @param list<array{0: string, 1: float|int|string}> $blocks
   * @param array{0: float, 1: float, 2: float}         $rgb    what Scratch's own color.js gives for the same blocks
   */
  #[DataProvider('penColors')]
  public function testPenColorChangesLikeInScratch(array $blocks, array $rgb): void
  {
    $colors = self::penAfterEach($blocks);
    $this->assertSame($rgb, end($colors));
  }

  /** @return iterable<string, array{0: list<array{0: string, 1: float|int|string}>, 1: array{0: float, 1: float, 2: float}}> */
  public static function penColors(): iterable
  {
    yield 'red' => [[['color to', 0]], [255.0, 0.0, 0.0]];
    yield 'cyan' => [[['color to', 50]], [0.0, 255.0, 255.0]];
    yield 'from the starting blue' => [[['color by', 10]], [152.0, 0.0, 255.0]];
    yield 'around the wheel' => [[['color by', 40]], [255.0, 86.0, 0.0]];
    yield 'wraps after 101' => [[['color to', 100.5]], [255.0, 7.0, 0.0]];
    yield 'below zero' => [[['color to', -10]], [255.0, 0.0, 137.0]];
    yield 'paler' => [[['saturation by', -60]], [153.0, 153.0, 255.0]];
    yield 'limited before the next change' => [[['brightness by', -150], ['brightness by', 40]], [0.0, 0.0, 102.0]];
    yield 'from a fixed color' => [[['color', '#ff8800'], ['color by', 25]], [0.0, 255.0, 8.0]];
    yield 'gray stays the same' => [[['color', '#020202'], ['brightness by', 0]], [2.0, 2.0, 2.0]];
    yield 'color stays the same' => [[['color', '#123456'], ['color by', 0]], [18.0, 52.0, 86.0]];
    yield 'from gray' => [[['color', '#808080'], ['saturation to', 50]], [128.0, 64.0, 64.0]];
  }

  public function testOnlySpritesThatChangeTheirPenRememberIt(): void
  {
    $xpath = new \DOMXPath(self::convertPen([['color', '#ff8800']]));
    $this->assertSame(0.0, $xpath->evaluate('count(//objectList/object[2]/userVariables/*)'));
    $this->assertSame(1.0, $xpath->evaluate('count(//brick[@type="SetPenColorBrick"])'));
  }

  public function testARandomPenColorIsDrawnOnce(): void
  {
    $xpath = new \DOMXPath(self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'pen', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'pen' => ['opcode' => 'pen_setPenColorParamTo', 'next' => null, 'inputs' => ['COLOR_PARAM' => [1, 'menu'], 'VALUE' => [3, 'random', [4, '50']]], 'fields' => []],
      'menu' => ['opcode' => 'pen_menu_colorParam', 'shadow' => true, 'inputs' => [], 'fields' => ['colorParam' => ['color', null]]],
      'random' => ['opcode' => 'operator_random', 'inputs' => ['FROM' => [1, [4, '1']], 'TO' => [1, [4, '200']]], 'fields' => []],
    ]));
    $this->assertSame(1.0, $xpath->evaluate('count(//*[type="FUNCTION" and value="RAND"])'));
  }

  public function testTooManyPenColorChangesAreRejected(): void
  {
    $this->expectException(ScratchConversionException::class);
    self::convertPen(array_fill(0, 2500, ['color by', 1]));
  }

  public function testPenTransparencyBecomesANote(): void
  {
    $xpath = new \DOMXPath(self::convertPen([['transparency by', 10]]));
    $this->assertSame('[Scratch] pen_changePenColorParamBy transparency is not supported in Pocket Code', self::text($xpath, '//brick[@type="NoteBrick"]//value'));
  }

  public function testSavedListItemsAreStoredWithOneBrickPerList(): void
  {
    $xml = self::convertBlocks([], ['lists' => [
      'l1' => ['items', [5, 'a,b', 'say "hi"', "two\nlines", 'C:\new', '']],
      'l2' => ['empty', []],
    ]]);
    $xpath = new \DOMXPath($xml);
    $this->assertSame(0.0, $xpath->evaluate('count(//brick[@type="AddItemToUserListBrick"])'));
    $this->assertSame('empty', $xpath->evaluate('string(//brick[@type="ClearUserListBrick"]/userList/name)'));
    $this->assertSame('items', $xpath->evaluate('string(//brick[@type="StoreCSVIntoUserListBrick"]/userList/name)'));
    $this->assertSame('1', $xpath->evaluate('normalize-space(//brick[@type="StoreCSVIntoUserListBrick"]//formula[@category="STORE_CSV_INTO_USERLIST_COLUMN"]/value)'));
    // Quotes double and backslashes double: opencsv reads both as escapes.
    $this->assertSame(
      "\"5\"\n\"a,b\"\n\"say \"\"hi\"\"\"\n\"two\nlines\"\n\"C:\\\\new\"\n\"\"",
      $xpath->evaluate('string(//brick[@type="StoreCSVIntoUserListBrick"]//formula[@category="STORE_CSV_INTO_USERLIST_CSV"]/value)'),
    );
  }

  /**
   * @param array<string, array<string, mixed>> $body blocks of the loop body, the first one is "b1"
   */
  #[DataProvider('loops')]
  public function testLoopsYieldAFramePerPassLikeScratch(string $opcode, array $body, bool $yields): void
  {
    $inputs = 'control_repeat' === $opcode ? ['TIMES' => [1, [6, '10']]] : [];
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'loop', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'loop' => ['opcode' => $opcode, 'next' => null, 'inputs' => [...$inputs, 'SUBSTACK' => [2, 'b1']], 'fields' => []],
      ...$body,
    ], ['variables' => ['v1' => ['v', 0]]]);
    $last = '//script[receivedMessage="__scratch green flag"]//loopBricks/brick[last()]';
    $this->assertSame($yields ? 1.0 : 0.0, (new \DOMXPath($xml))->evaluate('count('.$last.'[@type="WaitBrick"][.//value="TIMER"])'));
  }

  /** @return iterable<string, array{string, array<string, array<string, mixed>>, bool}> */
  public static function loops(): iterable
  {
    $set = ['b1' => ['opcode' => 'data_setvariableto', 'next' => null, 'inputs' => ['VALUE' => [1, [10, '1']]], 'fields' => ['VARIABLE' => ['v', 'v1']]]];
    $move = ['b1' => ['opcode' => 'motion_changexby', 'next' => null, 'inputs' => ['DX' => [1, [4, '1']]], 'fields' => []]];
    $wait = static fn (string $seconds): array => ['b1' => ['opcode' => 'control_wait', 'next' => null, 'inputs' => ['DURATION' => [1, [5, $seconds]]], 'fields' => []]];
    $if = static fn (array $inner): array => [
      'b1' => ['opcode' => 'control_if', 'next' => null, 'inputs' => ['SUBSTACK' => [2, 'i1']], 'fields' => []],
      'i1' => $inner,
    ];

    yield 'forever computing variables' => ['control_forever', $set, true];
    yield 'repeat until computing variables' => ['control_repeat_until', $set, true];
    yield 'while moving inside an if' => ['control_while', $if($move['b1']), true];
    yield 'counted loop moving a sprite' => ['control_repeat', $move, true];
    yield 'counted loop setting up variables' => ['control_repeat', $set, false];
    yield 'forever waiting a second' => ['control_forever', $wait('1'), false];
    yield 'forever with wait 0, which only yields' => ['control_forever', $wait('0'), true];
    yield 'forever waiting only sometimes' => ['control_forever', $if($wait('1')['b1']), true];
    yield 'empty forever' => ['control_forever', [], true];
  }

  public function testRepeatRoundsTheNumberOfTimesLikeScratch(): void
  {
    $times = static function (array $input): \DOMElement {
      $xml = self::convertBlocks([
        'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'repeat', 'topLevel' => true, 'inputs' => [], 'fields' => []],
        'repeat' => ['opcode' => 'control_repeat', 'next' => null, 'inputs' => ['TIMES' => $input], 'fields' => []],
        'x' => ['opcode' => 'data_variable', 'inputs' => [], 'fields' => ['VARIABLE' => ['x', 'v1']]],
      ], ['variables' => ['v1' => ['x', 0]]]);
      $formulas = (new \DOMXPath($xml))->query('//brick[@type="RepeatBrick"]/formulaList/formula');
      $formula = false === $formulas ? null : $formulas->item(0);
      self::assertInstanceOf(\DOMElement::class, $formula);

      return $formula;
    };

    $computed = $times([3, 'x', [6, '10']]);
    foreach (['4.4' => 4.0, '4.5' => 5.0, '0.5' => 1.0, '3' => 3.0, '-0.5' => 0.0] as $x => $runs) {
      $this->assertSame($runs, self::evaluate($computed, (float) $x), 'repeat '.$x);
    }

    $this->assertSame(3.0, self::evaluate($times([1, [6, '2.5']]), 0.0));
    $this->assertSame('NUMBER', self::child($times([1, [6, '10']]), 'type')?->textContent); // whole numbers stay as they are
  }

  public function testALoopWaitsForTheNextTickOfA30PerSecondClock(): void
  {
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'loop', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'loop' => ['opcode' => 'control_forever', 'next' => null, 'inputs' => [], 'fields' => []],
    ]);
    $waits = (new \DOMXPath($xml))->query('//brick[@type="ForeverBrick"]/loopBricks/brick[@type="WaitBrick"]/formulaList/formula');
    $wait = false === $waits ? null : $waits->item(0);
    $this->assertInstanceOf(\DOMElement::class, $wait);
    foreach ([0.0, 0.01, 1.0, 12.3456, 3600.02] as $timer) {
      $seconds = self::evaluate($wait, $timer) - 0.0167; // a display frame after the tick
      $this->assertGreaterThan(0.0, $seconds);
      $this->assertLessThanOrEqual(0.0333 + 1e-9, $seconds);
      $ticks = ($timer + $seconds) / 0.0333;
      $this->assertEqualsWithDelta(round($ticks), $ticks, 1e-6);
    }
  }

  public function testACountedLoopSettingVariablesInsideAnotherLoopYields(): void
  {
    $xml = self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'forever', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'forever' => ['opcode' => 'control_forever', 'next' => null, 'inputs' => ['SUBSTACK' => [2, 'repeat']], 'fields' => []],
      'repeat' => ['opcode' => 'control_repeat', 'next' => null, 'inputs' => ['TIMES' => [1, [6, '20']], 'SUBSTACK' => [2, 'set']], 'fields' => []],
      'set' => ['opcode' => 'data_changevariableby', 'next' => null, 'inputs' => ['VALUE' => [1, [4, '4']]], 'fields' => ['VARIABLE' => ['bounce', 'v1']]],
    ], ['variables' => ['v1' => ['bounce', 0]]]);
    $repeat = '//brick[@type="ForeverBrick"]/loopBricks/brick[@type="RepeatBrick"]';
    $this->assertSame(1.0, (new \DOMXPath($xml))->evaluate('count('.$repeat.'/loopBricks/brick[last()][@type="WaitBrick"][.//value="TIMER"])'));
  }

  public function testLoopsInABlockWithoutScreenRefreshDoNotYield(): void
  {
    $procedure = static fn (string $name, bool $warp): array => [
      $name.'def' => ['opcode' => 'procedures_definition', 'next' => $name.'loop', 'topLevel' => true, 'inputs' => ['custom_block' => [1, $name.'proto']], 'fields' => []],
      $name.'proto' => ['opcode' => 'procedures_prototype', 'shadow' => true, 'inputs' => [], 'fields' => [], 'mutation' => ['proccode' => $name, 'argumentids' => '[]', 'argumentnames' => '[]', 'warp' => $warp ? 'true' : 'false']],
      $name.'loop' => ['opcode' => 'control_forever', 'next' => null, 'inputs' => ['SUBSTACK' => [2, $name.'set']], 'fields' => []],
      $name.'set' => ['opcode' => 'data_setvariableto', 'next' => null, 'inputs' => ['VALUE' => [1, [10, '1']]], 'fields' => ['VARIABLE' => ['v', 'v1']]],
    ];
    $xml = self::convertBlocks([...$procedure('fast', true), ...$procedure('normal', false)], ['variables' => ['v1' => ['v', 0]]]);
    $xpath = new \DOMXPath($xml);
    $yields = static fn (string $refresh): mixed => $xpath->evaluate('count(//script[@type="UserDefinedScript"][screenRefresh="'.$refresh.'"]//loopBricks/brick[last()][@type="WaitBrick"][.//value="TIMER"])');
    $this->assertSame(0.0, $yields('false'));
    $this->assertSame(1.0, $yields('true'));
  }

  public function testACustomBlockNamedLikeANumberConverts(): void
  {
    $xml = self::convertBlocks([
      'def' => ['opcode' => 'procedures_definition', 'next' => null, 'topLevel' => true, 'inputs' => ['custom_block' => [1, 'proto']], 'fields' => []],
      'proto' => ['opcode' => 'procedures_prototype', 'shadow' => true, 'inputs' => [], 'fields' => [], 'mutation' => ['proccode' => '123', 'argumentids' => '[]', 'argumentnames' => '[]', 'warp' => 'false']],
    ]);

    $this->assertSame('123', (new \DOMXPath($xml))->evaluate('string(//userDefinedBrickLabel/label)'));
  }

  public function testACustomBlockKeepsItsInputsWhenANameHasHalfAnEmoji(): void
  {
    // ScratchFetcher has already repaired the project; argumentnames is JSON inside that JSON, and still has the half.
    $xpath = new \DOMXPath(self::convertBlocks([
      'def' => ['opcode' => 'procedures_definition', 'next' => 'say', 'topLevel' => true, 'inputs' => ['custom_block' => [1, 'proto']], 'fields' => []],
      'proto' => ['opcode' => 'procedures_prototype', 'shadow' => true, 'inputs' => [], 'fields' => [], 'mutation' => [
        'proccode' => 'greet %s %s',
        'argumentids' => '["id1","id2"]',
        'argumentnames' => '["who\ud83d","\ud83d\ude00"]',
        'warp' => 'false',
      ]],
      'say' => ['opcode' => 'looks_say', 'next' => null, 'inputs' => ['MESSAGE' => [3, 'who', [10, '']]], 'fields' => []],
      'who' => ['opcode' => 'argument_reporter_string_number', 'next' => null, 'inputs' => [], 'fields' => ['VALUE' => ["who\u{FFFD}", null]]],
      'flag' => ['opcode' => 'event_whenflagclicked', 'next' => 'call', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'call' => ['opcode' => 'procedures_call', 'next' => null, 'inputs' => ['id1' => [1, [10, 'world']], 'id2' => [1, [10, '!']]], 'fields' => [], 'mutation' => ['proccode' => 'greet %s %s']],
    ]));

    $call = '//brick[@type="UserDefinedBrick"]/formulaList/formula';
    $this->assertSame("who\u{FFFD}", self::text($xpath, $call.'[1]/@input'));
    $this->assertSame('world', self::text($xpath, $call.'[1]/value'));
    $this->assertSame('😀', self::text($xpath, $call.'[2]/@input'));
    $this->assertSame("who\u{FFFD}", self::text($xpath, '//script[@type="UserDefinedScript"]//formula[type="USER_DEFINED_BRICK_INPUT"]/value'));
  }

  public function testMismatchedProcedureArgumentsAndNonArrayShadowFieldsDoNotCrash(): void
  {
    $xml = self::convertBlocks([
      'def' => ['opcode' => 'procedures_definition', 'next' => 'say', 'topLevel' => true, 'inputs' => ['custom_block' => [1, 'proto']], 'fields' => []],
      'proto' => ['opcode' => 'procedures_prototype', 'shadow' => true, 'inputs' => [], 'fields' => [], 'mutation' => [
        'proccode' => 'greet %s',
        'argumentids' => '["id1","extra_id"]',
        'argumentnames' => '["who"]',
        'warp' => 'false',
      ]],
      'say' => ['opcode' => 'looks_say', 'next' => 'call', 'inputs' => ['MESSAGE' => [1, 'bad_shadow']], 'fields' => []],
      'bad_shadow' => ['opcode' => 'looks_costume', 'shadow' => true, 'inputs' => [], 'fields' => null],
      'call' => ['opcode' => 'procedures_call', 'next' => 'sw', 'inputs' => ['id1' => [1, [10, 'world']], 'extra_id' => [1, [10, 'ignored']]], 'fields' => [], 'mutation' => [
        'proccode' => 'greet %s',
      ]],
      'sw' => ['opcode' => 'looks_switchcostumeto', 'next' => null, 'inputs' => ['COSTUME' => [1, 'bad_shadow']], 'fields' => []],
    ]);

    $xpath = new \DOMXPath($xml);
    $this->assertSame(1.0, $xpath->evaluate('count(//brick[@type="UserDefinedBrick"]/formulaList/formula)'));
    $this->assertSame('who', $xpath->evaluate('string(//brick[@type="UserDefinedBrick"]/formulaList/formula/@input)'));
  }

  public function testNegativeCurrentCostumeIndexOnSpriteDoesNotCrash(): void
  {
    $image = new \Imagick();
    $image->newImage(1, 1, new \ImagickPixel('transparent'), 'png32');
    $png = $image->getImageBlob();
    $assetId = md5($png);
    $md5ext = $assetId.'.png';

    $xml = self::convertBlocks(
      [],
      [
        'currentCostume' => -1,
        'costumes' => [[
          'name' => 'costume1',
          'assetId' => $assetId,
          'md5ext' => $md5ext,
          'dataFormat' => 'png',
          'rotationCenterX' => 0,
          'rotationCenterY' => 0,
        ]],
      ],
      [$md5ext => $png],
    );

    $xpath = new \DOMXPath($xml);
    $this->assertSame(0.0, $xpath->evaluate('count(//object[@name="Sprite"]//brick[@type="SetLookBrick"])'));
  }

  public function testCharactersXmlForbidsAreRemovedFromNames(): void
  {
    // U+FFFE and U+FFFF are valid in Scratch but not in XML 1.0, so Pocket Code would reject the code.xml
    $xml = self::convertBlocks([], ['name' => "Ca\x01t\u{FFFE}\u{FFFF} 🐱"]);

    $this->assertSame(1.0, (new \DOMXPath($xml))->evaluate('count(//object[@name="Cat 🐱"])'));
  }

  /** @return int the number of references */
  private static function assertReferencesPointBack(\DOMDocument $xml): int
  {
    $references = (new \DOMXPath($xml))->query('//*[@reference]');
    self::assertNotFalse($references);
    foreach ($references as $reference) {
      self::assertInstanceOf(\DOMElement::class, $reference);
      $target = $reference;
      foreach (explode('/', $reference->getAttribute('reference')) as $step) {
        $target = '..' === $step ? $target->parentNode : self::child($target, $step);
        self::assertInstanceOf(\DOMElement::class, $target, 'Dangling reference '.$reference->getAttribute('reference'));
      }

      self::assertFalse($target->hasAttribute('reference'), 'Reference to a reference');
      self::assertSame(\DOMNode::DOCUMENT_POSITION_PRECEDING, $reference->compareDocumentPosition($target) & \DOMNode::DOCUMENT_POSITION_PRECEDING, 'Forward reference');
    }

    return $references->length;
  }

  /**
   * The names of the sounds, drums or instruments a brick picks and the seconds it waits, as Catroid runs custom
   * blocks and "if"s.
   *
   * @param float|string $x     value of the variable, or of the custom block's input
   * @param list<string> $names of the sprite's sounds, also the list to look a name up in
   *
   * @return list<string>
   */
  private static function soundsPlayed(\DOMXPath $xpath, \DOMElement $brick, float|string $x, array $names): array
  {
    $sound = self::child($brick, 'sound');
    if (null !== $sound) {
      $reference = $sound->getAttribute('reference');
      $name = $xpath->evaluate('string('.('' === $reference ? '.' : $reference).'/@name)', $sound);
      self::assertIsString($name);

      return [$name];
    }

    $selection = self::child($brick, 'drumSelection') ?? self::child($brick, 'instrumentSelection');
    if (null !== $selection) {
      return [$selection->textContent];
    }

    $formula = ($xpath->query('formulaList/formula', $brick) ?: null)?->item(0);
    self::assertInstanceOf(\DOMElement::class, $formula);
    $value = self::valueOf($formula, $x, $names);
    if ('WaitBrick' === $brick->getAttribute('type')) {
      return [(string) $value.' s'];
    }

    $custom = 'UserDefinedBrick' === $brick->getAttribute('type');
    $inside = match (true) {
      $custom => '//script[@type="UserDefinedScript"][userDefinedBrickID="'.self::child($brick, 'userDefinedBrickID')?->textContent.'"]/brickList/brick',
      0.0 !== $value => 'ifBranchBricks/brick',
      default => 'elseBranchBricks/brick',
    };
    $played = [];
    foreach ($xpath->query($inside, $brick) ?: [] as $inner) {
      self::assertInstanceOf(\DOMElement::class, $inner);
      $played = [...$played, ...self::soundsPlayed($xpath, $inner, $custom ? $value : $x, $names)];
    }

    return $played;
  }

  private static function evaluate(\DOMElement $element, float $x): float
  {
    $value = self::valueOf($element, $x, []);
    self::assertIsFloat($value);

    return $value;
  }

  /**
   * Evaluates a formula like Catroid's FormulaElement does, for the few element types the tests use.
   *
   * @param float|string $x    value of the variable, or of the custom block's input
   * @param list<string> $list the items of the user list
   */
  private static function valueOf(\DOMElement $element, float|string $x, array $list): float|string
  {
    $child = static fn (string $name): ?\DOMElement => self::child($element, $name);
    $type = (string) $child('type')?->textContent;
    $value = (string) $child('value')?->textContent;
    $left_child = $child('leftChild');
    $right_child = $child('rightChild');
    $left = null === $left_child ? null : self::valueOf($left_child, $x, $list);
    $right = null === $right_child ? 0.0 : self::valueOf($right_child, $x, $list);
    if ('INDEX_OF_ITEM' === $value) {
      $index = array_search($left, $list, true);

      return false === $index ? 0.0 : (float) ($index + 1);
    }

    if ('IF_THEN_ELSE' === $value || 'SUBTEXT' === $value) {
      $third_child = self::child($element, 'additionalChildren')?->firstElementChild;
      self::assertInstanceOf(\DOMElement::class, $third_child);
      $third = self::valueOf($third_child, $x, $list);

      if ('IF_THEN_ELSE' === $value) {
        return 0.0 === $left ? $third : $right;
      }

      $text = self::javaText($third);

      return $right > \strlen($text) ? '' : substr($text, (int) $left - 1, (int) $right - (int) $left + 1); // nothing if the end is past the text
    }

    if ('LETTER' === $value) {
      return self::javaText($right)[(int) $left - 1] ?? '';
    }

    if ('LENGTH' === $value) {
      $of_variable = null !== $left_child && 'USER_VARIABLE' === self::child($left_child, 'type')?->textContent;

      if (\is_float($left) && is_nan($left)) {
        return $of_variable ? 3.0 : 0.0;
      }

      return (float) \strlen($of_variable ? (string) $left : self::javaText($left ?? ''));
    }

    if ('JOIN' === $value) { // leaves a last zero after the decimal point out, see NumberFormats.trimTrailingCharacters
      return implode('', array_map(static function (float|string $part): string {
        $text = self::javaText($part);

        return 1 === preg_match('/^(-?[1-9]\d*|0)\.(0|\d*[1-9]0)$/', $text) ? rtrim(substr($text, 0, -1), '.') : $text;
      }, [$left ?? '', $right]));
    }

    if (\in_array($type, ['OPERATOR', 'FUNCTION'], true)) { // text is no number in an operator, and 0 in a function
      $left = null === $left || is_numeric($left) ? $left : ('OPERATOR' === $type ? NAN : 0.0);
      $right = is_numeric($right) ? $right : NAN;
    }

    return match ($type.' '.$value) {
      'NUMBER '.$value => (float) $value,
      'USER_VARIABLE x', 'SENSOR TIMER', 'USER_DEFINED_BRICK_INPUT '.$value => $x,
      'USER_LIST '.$value, 'STRING '.$value => $value,
      'BRACKET ' => $right,
      'OPERATOR PLUS' => (float) $left + (float) $right,
      'OPERATOR MINUS' => null === $left ? -(float) $right : (float) $left - (float) $right,
      'OPERATOR MULT' => (float) $left * (float) $right,
      'OPERATOR DIVIDE' => (float) $left / (float) $right,
      'OPERATOR GREATER_THAN' => (float) ((float) $left > (float) $right),
      'OPERATOR SMALLER_OR_EQUAL' => (float) ((float) $left <= (float) $right),
      'FUNCTION ROUND' => (float) max(PHP_INT_MIN, min(PHP_INT_MAX, floor((float) $left + 0.5))), // Java's Math.round to long
      'FUNCTION FLOOR' => floor((float) $left),
      'FUNCTION ABS' => abs((float) $left),
      'FUNCTION MIN' => min((float) $left, (float) $right),
      'FUNCTION MAX' => max((float) $left, (float) $right),
      default => throw new \LogicException('Unexpected formula element '.$value),
    };
  }

  /** String.valueOf() of a value in Catroid, where every number is a double. */
  private static function javaText(float|string $value): string
  {
    if (!\is_float($value) || is_nan($value)) {
      return \is_float($value) ? 'NaN' : $value;
    }

    $exponent = abs($value) >= 1e7 ? (int) floor(log10(abs($value))) : 0;
    $digits = (string) ($value / 10.0 ** (float) $exponent);

    return $digits.(str_contains($digits, '.') ? '' : '.0').(0 === $exponent ? '' : 'E'.$exponent);
  }

  /** @param array<string, mixed> $value */
  private static function firstLetterOf(array $value): \DOMElement
  {
    return self::formula(self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'say', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'say' => ['opcode' => 'looks_say', 'next' => null, 'inputs' => ['MESSAGE' => [3, 'letter', [10, '']]], 'fields' => []],
      'letter' => ['opcode' => 'operator_letter_of', 'inputs' => ['LETTER' => [1, [6, '1']], 'STRING' => [3, 'value', [10, '']]], 'fields' => []],
      'value' => $value,
    ], ['variables' => ['v1' => ['x', 0]]]), '//brick[@type="SayBubbleBrick"]/formulaList/formula', 0);
  }

  private static function formula(\DOMDocument $xml, string $path, int $position): \DOMElement
  {
    $formulas = (new \DOMXPath($xml))->query($path);
    $formula = false === $formulas ? null : $formulas->item($position);
    self::assertInstanceOf(\DOMElement::class, $formula);

    return $formula;
  }

  /**
   * A sprite with these pen blocks in a row: ["color", "#ff8800"], ["saturation by", -10].
   *
   * @param list<array{0: string, 1: float|int|string}> $pen
   */
  private static function convertPen(array $pen): \DOMDocument
  {
    $blocks = ['hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'pen0', 'topLevel' => true, 'inputs' => [], 'fields' => []]];
    foreach ($pen as $i => [$what, $value]) {
      [$param, $verb] = [...explode(' ', $what), ''];
      $number = [1, [4, (string) $value]];
      [$opcode, $inputs] = match (true) {
        '' === $verb => ['pen_setPenColorToColor', ['COLOR' => [1, [9, $value]]]],
        default => ['to' === $verb ? 'pen_setPenColorParamTo' : 'pen_changePenColorParamBy', ['COLOR_PARAM' => [1, 'menu'.$i], 'VALUE' => $number]],
      };
      $blocks['pen'.$i] = ['opcode' => $opcode, 'next' => 'pen'.($i + 1), 'inputs' => $inputs, 'fields' => []];
      $blocks['menu'.$i] = ['opcode' => 'pen_menu_colorParam', 'shadow' => true, 'inputs' => [], 'fields' => ['colorParam' => [$param, null]]];
    }

    return self::convertBlocks($blocks);
  }

  /**
   * Runs the converted pen blocks. Like Pocket Code, it cuts the decimals of red, green and blue off.
   *
   * @param list<array{0: string, 1: float|int|string}> $pen
   *
   * @return list<list<float>> the red, green and blue that each block sets
   */
  private static function penAfterEach(array $pen): array
  {
    $xpath = new \DOMXPath(self::convertPen($pen));
    $variables = [];
    $set = [];
    foreach (['__scratch init sprites', '__scratch green flag'] as $message) {
      foreach ($xpath->query('//objectList/object[2]/scriptList/script[receivedMessage="'.$message.'"]/brickList/brick') ?: [] as $brick) {
        self::assertInstanceOf(\DOMElement::class, $brick);
        if (!\in_array($brick->getAttribute('type'), ['SetVariableBrick', 'SetPenColorBrick'], true)) {
          continue;
        }

        foreach ($xpath->query('.//*[type="USER_VARIABLE"]', $brick) ?: [] as $use) {
          self::assertInstanceOf(\DOMElement::class, $use);
          $value = self::child($use, 'value');
          $type = self::child($use, 'type');
          self::assertNotNull($value);
          self::assertNotNull($type);
          $value->textContent = (string) $variables[$value->textContent];
          $type->textContent = 'NUMBER';
        }

        $values = [];
        foreach ($xpath->query('formulaList/formula', $brick) ?: [] as $formula) {
          self::assertInstanceOf(\DOMElement::class, $formula);
          $values[] = self::evaluate($formula, 0.0);
        }

        if ('SetVariableBrick' === $brick->getAttribute('type')) {
          // Later uses only point back to the variable, so take it from the brick that has it in full.
          $variables[self::variableName($xpath, $brick)] = $values[0];
        } else {
          $set[] = array_map(floor(...), $values);
        }
      }
    }

    return $set;
  }

  /** The name of the variable a brick sets, following its reference. */
  private static function variableName(\DOMXPath $xpath, \DOMElement $brick): string
  {
    $variable = self::child($brick, 'userVariable');
    while (null !== $variable && $variable->hasAttribute('reference')) {
      $target = ($xpath->query($variable->getAttribute('reference'), $variable) ?: null)?->item(0);
      $variable = $target instanceof \DOMElement ? $target : null;
    }

    self::assertInstanceOf(\DOMElement::class, $variable);

    return self::text(new \DOMXPath($variable->ownerDocument ?? new \DOMDocument()), $variable->getNodePath().'//name');
  }

  /**
   * A sprite that plays the sound its variable x picks. The first one takes half a second, each other half a second more.
   *
   * @param list<string>                        $names  of its sounds
   * @param array<string, array<string, mixed>> $blocks more blocks; one called x picks the sound instead
   */
  private static function convertPlayingX(string $opcode, array $names, array $blocks = []): \DOMDocument
  {
    return self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'play', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'play' => ['opcode' => $opcode, 'next' => null, 'inputs' => ['SOUND_MENU' => [3, 'x', 'menu']], 'fields' => []],
      'menu' => ['opcode' => 'sound_sounds_menu', 'shadow' => true, 'inputs' => [], 'fields' => ['SOUND_MENU' => ['pop', null]]],
      'x' => ['opcode' => 'data_variable', 'inputs' => [], 'fields' => ['VARIABLE' => ['x', 'v1']]],
      ...$blocks,
    ], [
      'variables' => ['v1' => ['x', 0]],
      'sounds' => array_map(static fn (string $name, int $i): array => [
        'name' => $name, 'md5ext' => 'a.mp3', 'assetId' => 'a', 'dataFormat' => 'mp3', 'rate' => 48000, 'sampleCount' => 24000 * ($i + 1),
      ], $names, array_keys($names)),
    ], ['a.mp3' => 'ID3']);
  }

  /**
   * A sprite that plays the drum, or sets the instrument, that its variable x picks.
   *
   * @param array<string, array<string, mixed>> $blocks more blocks; one called x picks instead
   */
  private static function convertPickingX(string $opcode, array $blocks = []): \DOMDocument
  {
    [$input, $inputs] = 'music_playDrumForBeats' === $opcode ? ['DRUM', ['BEATS' => [1, [4, '0.25']]]] : ['INSTRUMENT', []];

    return self::convertBlocks([
      'hat' => ['opcode' => 'event_whenflagclicked', 'next' => 'pick', 'topLevel' => true, 'inputs' => [], 'fields' => []],
      'pick' => ['opcode' => $opcode, 'next' => null, 'inputs' => [$input => [3, 'x', 'menu'], ...$inputs], 'fields' => []],
      'menu' => ['opcode' => 'music_menu_'.$input, 'shadow' => true, 'inputs' => [], 'fields' => [$input => ['1', null]]],
      'x' => ['opcode' => 'data_variable', 'inputs' => [], 'fields' => ['VARIABLE' => ['x', 'v1']]],
      ...$blocks,
    ], ['variables' => ['v1' => ['x', 0]]]);
  }

  /**
   * @param array<string, array<string, mixed>> $blocks blocks of a single sprite
   * @param array<string, mixed>                $sprite overrides for the sprite target
   * @param array<string, string>               $assets md5ext => bytes
   */
  private static function convertBlocks(array $blocks, array $sprite = [], array $assets = [], array $monitors = []): \DOMDocument
  {
    return self::convertProject(['targets' => [
      ['isStage' => true, 'name' => 'Stage', 'variables' => [], 'lists' => [], 'blocks' => [], 'costumes' => [], 'sounds' => []],
      [...['isStage' => false, 'name' => 'Sprite', 'variables' => [], 'lists' => [], 'blocks' => $blocks, 'costumes' => [], 'sounds' => []], ...$sprite],
    ], 'monitors' => $monitors], $assets);
  }

  /**
   * @param array<string, mixed>  $project
   * @param array<string, string> $assets  md5ext => bytes
   */
  private static function convertProject(array $project, array $assets = [], string $title = 'Blocks'): \DOMDocument
  {
    $archive = (string) tempnam(sys_get_temp_dir(), 'scratch-test');
    (new ScratchToCatrobatConverter(new AssetNormalizer()))->convert(1, $project, ['title' => $title], $assets, null, $archive);
    $zip = new \ZipArchive();
    $zip->open($archive);
    $xml = new \DOMDocument();
    $xml->loadXML((string) $zip->getFromName('code.xml') ?: '<program/>');

    return $xml;
  }

  private static function text(\DOMXPath $xpath, string $path): string
  {
    $value = $xpath->evaluate('string('.$path.')');
    self::assertIsString($value);

    return $value;
  }

  private static function child(\DOMElement $parent, string $step): ?\DOMElement
  {
    if (1 !== preg_match('/^([^\[]+)(?:\[(\d+)])?$/', $step, $match)) {
      return null;
    }

    $index = (int) ($match[2] ?? 1);
    foreach ($parent->childNodes as $child) {
      if ($child instanceof \DOMElement && $child->tagName === $match[1] && 0 === --$index) {
        return $child;
      }
    }

    return null;
  }
}
