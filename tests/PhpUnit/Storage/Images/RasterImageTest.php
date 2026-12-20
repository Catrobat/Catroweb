<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Storage\Images;

use App\Api\Services\GeneralValidator;
use App\Storage\Images\RasterImage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(RasterImage::class)]
class RasterImageTest extends TestCase
{
  private const string MVG = "push graphic-context\nviewbox 0 0 1 1\nfill red\nrectangle 0,0 1,1\npop graphic-context\n";

  private const string SVG = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>';

  #[DataProvider('provideScriptFormats')]
  public function testSniffRejectsScriptFormats(string $bytes): void
  {
    $this->assertNull(RasterImage::sniff($bytes));
  }

  public function testSniffNamesRasterFormats(): void
  {
    $this->assertSame('png', RasterImage::sniff("\x89PNG\r\n\x1a\n...."));
    $this->assertSame('jpeg', RasterImage::sniff("\xFF\xD8\xFF\xE0...."));
    $this->assertSame('gif', RasterImage::sniff('GIF89a....'));
    $this->assertSame('webp', RasterImage::sniff('RIFF....WEBPVP8 '));
    $this->assertSame('bmp', RasterImage::sniff('BM....'));
  }

  #[DataProvider('provideScriptFormats')]
  #[RequiresPhpExtension('imagick')]
  public function testRejectsScriptFormatsLabelledAsPng(string $bytes): void
  {
    $this->assertFalse(GeneralValidator::validateImageDataUrl('data:image/png;base64,'.base64_encode($bytes)));
    $this->expectException(\ImagickException::class);
    RasterImage::read($bytes);
  }

  public static function provideScriptFormats(): array
  {
    return [
      'MVG' => [self::MVG],
      'SVG' => [self::SVG],
      'MSL' => ['<?xml version="1.0"?><image><read size="1x1" filename="xc:red"/></image>'],
      'TEXT' => ['plain text'],
    ];
  }

  #[RequiresPhpExtension('imagick')]
  public function testReadsPngAndJpeg(): void
  {
    foreach (['png', 'jpeg'] as $format) {
      $image = new \Imagick();
      $image->newImage(4, 3, new \ImagickPixel('red'), $format);

      $read = RasterImage::read($image->getImageBlob());
      $this->assertSame(4, $read->getImageWidth());
      $this->assertSame(3, $read->getImageHeight());
    }
  }

  #[RequiresPhpExtension('imagick')]
  #[RequiresPhpExtension('fileinfo')]
  public function testUploadFormsAcceptExactlyTheFormatsReadAccepts(): void
  {
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    foreach (RasterImage::FORMATS as $format) {
      $image = new \Imagick();
      $image->newImage(4, 3, new \ImagickPixel('red'), $format);

      $this->assertContains($finfo->buffer($image->getImageBlob()), RasterImage::MIME_TYPES, $format);
    }

    foreach ([self::SVG, self::MVG] as $bytes) {
      $this->assertNotContains($finfo->buffer($bytes), RasterImage::MIME_TYPES);
    }
  }

  #[RequiresPhpExtension('imagick')]
  public function testRejectsAFormatTheCallerDoesNotAllow(): void
  {
    $image = new \Imagick();
    $image->newImage(1, 1, new \ImagickPixel('red'), 'webp');

    $this->expectException(\ImagickException::class);
    RasterImage::read($image->getImageBlob(), ['png', 'jpeg']);
  }

  #[RequiresPhpExtension('imagick')]
  public function testRejectsHugeDimensionsBeforeDecoding(): void
  {
    // A PNG header that claims 20000x20000 pixels.
    $ihdr = 'IHDR'.pack('NNCCCCC', 20_000, 20_000, 8, 6, 0, 0, 0);
    $png = "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr)).pack('N', 0).'IEND'.pack('N', crc32('IEND'));

    $this->expectException(\ImagickException::class);
    RasterImage::read($png);
  }

  #[RequiresPhpExtension('imagick')]
  public function testRejectsTooManyFrames(): void
  {
    $gif = new \Imagick();
    for ($i = 0; $i < 101; ++$i) {
      $gif->newImage(1, 1, new \ImagickPixel(0 === $i % 2 ? 'red' : 'blue'), 'gif');
    }

    $this->expectException(\ImagickException::class);
    RasterImage::read($gif->getImagesBlob());
  }
}
