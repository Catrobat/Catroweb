<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\Scratch;

use App\Project\Scratch\Converter\AssetNormalizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * @internal
 */
#[CoversClass(AssetNormalizer::class)]
final class AssetNormalizerTest extends TestCase
{
  public function testSvgDimensionsIgnoreHyphenatedAttributes(): void
  {
    $method = new \ReflectionMethod(AssetNormalizer::class, 'svgSize');

    $this->assertSame([24, 32], $method->invoke(null, '<svg width="24" height="32" stroke-width="2" line-height="3"></svg>'));
    $this->assertSame([40, 60], $method->invoke(null, '<svg viewBox="0 0 40 60" stroke-width="2" line-height="3"></svg>'));
    $this->assertSame([24, 32], $method->invoke(null, "<svg\nwidth='24px'\theight='32px'></svg>"));
  }

  /** A costume is just as wide as its text, so a wider font would cut off the last letters. */
  #[DataProvider('scratchFonts')]
  public function testTextsAreAsWideAsInScratch(string $font, int $width, bool $scratch2 = false): void
  {
    if (null === (new ExecutableFinder())->find('rsvg-convert')) {
      $this->markTestSkipped('rsvg-convert is not installed (it is in the app image).');
    }

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="160"><g transform="translate(10 50)"><text '.$font.' font-size="40">Play again</text></g></svg>';
    $costume = ['dataFormat' => 'svg', 'scratch2' => $scratch2, 'rotationCenterX' => 200, 'rotationCenterY' => 80];
    $image = new \Imagick();
    $image->readImageBlob((new AssetNormalizer())->costumeToPng($svg, $costume, microtime(true) + 30.0));
    $image->trimImage(0);

    // DejaVu Sans, which the server used instead, needs 201 pixels.
    $this->assertEqualsWithDelta($width, $image->getImageWidth(), 3.0);
  }

  /** @return iterable<string, array{0: string, 1: int, 2?: bool}> font attribute, width of "Play again" in Scratch */
  public static function scratchFonts(): iterable
  {
    yield 'Sans Serif' => ['font-family="Sans Serif"', 191];
    yield 'Serif' => ['font-family="Serif"', 168];
    yield 'Handwriting' => ['font-family="Handwriting"', 161];
    yield 'Marker' => ['font-family="Marker"', 207];
    yield 'Curly' => ['font-family="Curly"', 176];
    yield 'Pixel' => ['font-family="Pixel"', 207];
    yield 'Scratch' => ['font-family="Scratch"', 157];
    yield 'Scratch 2, no font' => ['', 191, true];
    yield 'Scratch 2, Helvetica' => ['font-family="Helvetica"', 191, true];
    yield 'Scratch 2, Donegal' => ['font-family="Donegal"', 168, true];
    yield 'Scratch 2, Gloria' => ['font-family="Gloria"', 161, true];
    yield 'Scratch 2, Mystery' => ['font-family="Mystery"', 176, true];
  }

  public function testLongSoundsBecomeMp3AndShortOnesStayWav(): void
  {
    $sox = new Process(['sox', '-h']);
    $sox->run();
    if (!str_contains($sox->getOutput(), ' mp3 ')) {
      $this->markTestSkipped('sox has no MP3 support (libsox-fmt-mp3)');
    }

    $normalizer = new AssetNormalizer();
    $deadline = microtime(true) + 30.0;

    [$long, $extension] = $normalizer->playableSound(self::pcmWav(4), ['dataFormat' => 'wav'], $deadline);
    $this->assertSame('mp3', $extension);
    $this->assertLessThan(\strlen(self::pcmWav(4)) / 4, \strlen($long));

    $short = self::pcmWav(1);
    $this->assertSame([$short, 'wav'], $normalizer->playableSound($short, ['dataFormat' => 'wav'], $deadline));
  }

  public function testCostumesArePaletteQuantizedWhenPngquantIsInstalled(): void
  {
    $pngquant = new Process(['pngquant', '--version']);
    $pngquant->run();
    if (!$pngquant->isSuccessful()) {
      $this->markTestSkipped('pngquant is not installed');
    }

    $image = new \Imagick();
    $image->newPseudoImage(300, 200, 'plasma:red-blue');
    $image->setImageFormat('png32');
    $rgba = $image->getImageBlob();

    $png = (new AssetNormalizer())->costumeToPng($rgba, ['dataFormat' => 'png', 'rotationCenterX' => 150, 'rotationCenterY' => 100], microtime(true) + 30.0);

    $this->assertSame(3, \ord($png[25]), 'PNG color type 3 (palette)');
    $this->assertLessThan(\strlen($rgba), \strlen($png));
  }

  public function testWavFormatCodeHandlesValidAndMalformedRiffHeaders(): void
  {
    $method = new \ReflectionMethod(AssetNormalizer::class, 'wavFormatCode');

    $this->assertSame(1, $method->invoke(null, self::pcmWav(1)));
    $this->assertNull($method->invoke(null, 'not-a-wav'));
    $this->assertNull($method->invoke(null, 'RIFF'.pack('V', 4).'AVI '));
    // Truncated fmt chunk (only 1 byte payload instead of at least 2) must return null rather than 0.
    $this->assertNull($method->invoke(null, 'RIFF'.pack('V', 13).'WAVEfmt '.pack('V', 1).'x'));
    // Chunk size larger than remaining buffer must stop cleanly without reading out of bounds.
    $this->assertNull($method->invoke(null, 'RIFF'.pack('V', 100).'WAVEJUNK'.pack('V', 9999).'fmt '.pack('Vvv', 16, 1, 1)));
    // High-bit / overflowing chunk size must not cause negative offset jumps or infinite loops.
    $this->assertNull($method->invoke(null, 'RIFF'.pack('V', 100).'WAVEJUNK'.pack('V', 0xFFFFFFF8).'fmt '.pack('Vvv', 16, 1, 1)));
  }

  public function testCostumeToPngGuardsNonFiniteRotationCenter(): void
  {
    $image = new \Imagick();
    $image->newImage(10, 10, new \ImagickPixel('red'), 'png32');
    $bytes = $image->getImageBlob();

    $png = (new AssetNormalizer())->costumeToPng($bytes, [
      'dataFormat' => 'png',
      'rotationCenterX' => INF,
      'rotationCenterY' => NAN,
    ], microtime(true) + 30.0);

    $this->assertNotSame('', $png);
  }

  /** A 440 Hz tone as 16-bit mono PCM WAV at 44.1 kHz. */
  private static function pcmWav(int $seconds): string
  {
    $samples = '';
    for ($i = 0; $i < 44_100 * $seconds; ++$i) {
      $samples .= pack('v', (int) (8000.0 * sin(2.0 * M_PI * 440.0 * (float) $i / 44_100.0)) & 0xFFFF);
    }

    return 'RIFF'.pack('V', 36 + \strlen($samples)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 44_100, 88_200, 2, 16).'data'.pack('V', \strlen($samples)).$samples;
  }
}
