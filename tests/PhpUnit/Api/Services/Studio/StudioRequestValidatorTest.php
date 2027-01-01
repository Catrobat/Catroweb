<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Studio;

use App\Api\Services\Studio\StudioRequestValidator;
use App\DB\Entity\Studio\Studio;
use App\Studio\StudioManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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

  #[Group('unit')]
  #[DataProvider('provideNamesWithinTheLimits')]
  public function testNameLengthIsCountedInCharacters(string $name): void
  {
    $wrapper = $this->buildValidator()->validateCreate($name, 'Description', null, 'en');

    $this->assertFalse($wrapper->hasError(), implode(', ', $wrapper->getErrors()));
  }

  public static function provideNamesWithinTheLimits(): \Generator
  {
    yield 'ASCII at the maximum' => [str_repeat('a', 180)];
    yield 'Cyrillic at the maximum' => [str_repeat('я', 180)];
    yield 'Chinese at the maximum' => [str_repeat('猫', 180)];
    yield 'Chinese at the minimum' => ['熊猫队'];
  }

  #[Group('unit')]
  public function testNameOverTheMaximumIsTooLong(): void
  {
    $wrapper = $this->buildValidator()->validateCreate(str_repeat('я', 181), 'Description', null, 'en');

    $this->assertSame('api.createStudio.nameTooLong', $wrapper->getError('name'));
  }

  #[Group('unit')]
  public function testNameUnderTheMinimumIsTooShortEvenWithMultiByteCharacters(): void
  {
    $wrapper = $this->buildValidator()->validateCreate('熊猫', 'Description', null, 'en');

    $this->assertSame('api.createStudio.nameTooShort', $wrapper->getError('name'));
  }

  #[Group('unit')]
  public function testDescriptionLengthIsCountedInCharacters(): void
  {
    $validator = $this->buildValidator();

    $this->assertFalse($validator->validateCreate('Valid Studio', str_repeat('ü', 3000), null, 'en')->hasError());
    $this->assertSame(
      'api.createStudio.descriptionTooLong',
      $this->buildValidator()->validateCreate('Valid Studio', str_repeat('ü', 3001), null, 'en')->getError('description'),
    );
  }

  /**
   * Name lookups ignore case and accents (utf8mb4_unicode_ci), so a new spelling of the own name finds the own studio.
   */
  #[Group('unit')]
  #[DataProvider('provideNewSpellingsOfTheOwnName')]
  public function testRenamingAStudioToANewSpellingOfItsOwnNameIsAllowed(string $new_name): void
  {
    $studio = $this->createStudio('studio-1', 'Panda Gang');
    $studio_manager = $this->createStub(StudioManager::class);
    $studio_manager->method('findStudioByName')->willReturn($studio);

    $wrapper = $this->buildValidator($studio_manager)->validateUpdate($studio, $new_name, null, null, 'en');

    $this->assertFalse($wrapper->hasError(), implode(', ', $wrapper->getErrors()));
  }

  public static function provideNewSpellingsOfTheOwnName(): \Generator
  {
    yield 'lowercase' => ['panda gang'];
    yield 'uppercase' => ['PANDA GANG'];
    yield 'accent' => ['Pända Gang'];
  }

  #[Group('unit')]
  public function testRenamingAStudioToTheNameOfAnotherStudioIsRefused(): void
  {
    $studio_manager = $this->createStub(StudioManager::class);
    $studio_manager->method('findStudioByName')->willReturn($this->createStudio('studio-2', 'Koala Club'));

    $wrapper = $this->buildValidator($studio_manager)->validateUpdate($this->createStudio('studio-1', 'Panda Gang'), 'koala club', null, null, 'en');

    $this->assertSame('api.createStudio.nameAlreadyInUse', $wrapper->getError('name'));
  }

  #[Group('unit')]
  public function testCreatingAStudioWithTheNameOfAnExistingStudioIsRefused(): void
  {
    $studio_manager = $this->createStub(StudioManager::class);
    $studio_manager->method('findStudioByName')->willReturn($this->createStudio('studio-1', 'Panda Gang'));

    $wrapper = $this->buildValidator($studio_manager)->validateCreate('panda gang', 'Description', null, 'en');

    $this->assertSame('api.createStudio.nameAlreadyInUse', $wrapper->getError('name'));
  }

  #[Group('unit')]
  public function testShortNamePaddedWithSpacesIsRejectedAsTooShort(): void
  {
    $wrapper = $this->buildValidator()->validateCreate('  ab  ', 'Description', null, 'en');

    $this->assertSame('api.createStudio.nameTooShort', $wrapper->getError('name'));
  }

  #[Group('unit')]
  public function testDuplicateNameWithSurroundingSpacesIsCheckedTrimmed(): void
  {
    $studio_manager = $this->createMock(StudioManager::class);
    $studio_manager->expects($this->once())->method('findStudioByName')->with('Panda Gang')->willReturn($this->createStudio('studio-1', 'Panda Gang'));

    $wrapper = $this->buildValidator($studio_manager)->validateCreate('  Panda Gang  ', 'Description', null, 'en');

    $this->assertSame('api.createStudio.nameAlreadyInUse', $wrapper->getError('name'));
  }

  private function createStudio(string $id, string $name): Studio
  {
    $studio = new Studio();
    $studio->setId($id);
    $studio->setName($name);

    return $studio;
  }

  private static function minimalPngBase64(): string
  {
    return 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
  }
}
