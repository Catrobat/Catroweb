<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Studio;

use App\Api\Services\Studio\StudioRequestValidator;
use App\Studio\StudioManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(StudioRequestValidator::class)]
final class StudioRequestValidatorTest extends TestCase
{
  private function buildValidator(?StudioManager $studio_manager = null): StudioRequestValidator
  {
    $validator = $this->createStub(ValidatorInterface::class);
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnArgument(0);
    $studio_manager ??= $this->createStub(StudioManager::class);

    return new StudioRequestValidator($validator, $translator, $studio_manager);
  }

  #[Group('unit')]
  public function testInvalidUploadReturnsInvalidErrorWithoutInvokingImagick(): void
  {
    $file = $this->createMock(UploadedFile::class);
    $file->method('isValid')->willReturn(false);
    $file->expects($this->never())->method('getPathname');

    $wrapper = $this->buildValidator()->validateCreate('Valid Studio', 'Description', $file, 'en');

    $this->assertTrue($wrapper->hasError());
    $this->assertSame('api.createStudio.imageFileInvalid', $wrapper->getError('image_file'));
  }

  #[Group('unit')]
  public function testInvalidMimeTypeIsNotOverwrittenByImagick(): void
  {
    $file = $this->createMock(UploadedFile::class);
    $file->method('isValid')->willReturn(true);
    $file->method('getMimeType')->willReturn('text/plain');
    $file->expects($this->never())->method('getPathname');

    $wrapper = $this->buildValidator()->validateCreate('Valid Studio', 'Description', $file, 'en');

    $this->assertTrue($wrapper->hasError());
    $this->assertSame('api.createStudio.imageFileInvalidType', $wrapper->getError('image_file'));
  }

  #[Group('unit')]
  public function testOversizedImageReturnsTooLargeErrorWithoutInvokingImagick(): void
  {
    $file = $this->createMock(UploadedFile::class);
    $file->method('isValid')->willReturn(true);
    $file->method('getMimeType')->willReturn('image/png');
    $file->method('getSize')->willReturn(1048577);
    $file->expects($this->never())->method('getPathname');

    $wrapper = $this->buildValidator()->validateCreate('Valid Studio', 'Description', $file, 'en');

    $this->assertTrue($wrapper->hasError());
    $this->assertSame('api.createStudio.imageFileTooLarge', $wrapper->getError('image_file'));
  }

  #[Group('unit')]
  public function testUnreadableFileSizeReturnsInvalidErrorWithoutInvokingImagick(): void
  {
    $file = $this->createMock(UploadedFile::class);
    $file->method('isValid')->willReturn(true);
    $file->method('getMimeType')->willReturn('image/png');
    $file->method('getSize')->willReturn(false);
    $file->expects($this->never())->method('getPathname');

    $wrapper = $this->buildValidator()->validateCreate('Valid Studio', 'Description', $file, 'en');

    $this->assertTrue($wrapper->hasError());
    $this->assertSame('api.createStudio.imageFileInvalid', $wrapper->getError('image_file'));
  }

  #[Group('unit')]
  public function testValidPngPassesValidation(): void
  {
    $tmp_path = tempnam(sys_get_temp_dir(), 'studio_validator_');
    $this->assertIsString($tmp_path);

    $png_bytes = base64_decode(self::minimalPngBase64(), true);
    $this->assertIsString($png_bytes);
    file_put_contents($tmp_path, $png_bytes);

    try {
      $file = new UploadedFile($tmp_path, 'cover.png', 'image/png', null, true);
      $wrapper = $this->buildValidator()->validateCreate('Valid Studio', 'Description', $file, 'en');

      $this->assertFalse($wrapper->hasError(), implode(', ', $wrapper->getErrors()));
    } finally {
      @unlink($tmp_path);
    }
  }

  private static function minimalPngBase64(): string
  {
    return 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
  }
}
