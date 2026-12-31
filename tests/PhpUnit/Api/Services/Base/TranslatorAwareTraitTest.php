<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Base;

use App\Api\Services\Base\TranslatorAwareTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(TranslatorAwareTraitTestClass::class)]
final class TranslatorAwareTraitTest extends TestCase
{
  protected TranslatorAwareTraitTestClass $object;

  #[\Override]
  protected function setUp(): void
  {
    $this->object = new TranslatorAwareTraitTestClass();
  }

  #[Group('integration')]
  public function testTestTraitExists(): void
  {
    $this->assertTrue(trait_exists(TranslatorAwareTrait::class));
  }

  #[Group('unit')]
  public function test(): void
  {
    $this->object = $this->getMockBuilder(TranslatorAwareTraitTestClass::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['trans'])
      ->getMock()
    ;

    $this->object->expects($this->once())->method('trans');
    $this->object->__('id');
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testTransSuccess(): void
  {
    $translator = $this->createMock(TranslatorInterface::class);
    $translator->expects($this->once())->method('trans')->willReturn('en');
    $this->object = $this->getMockBuilder(TranslatorAwareTraitTestClass::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['sanitizeLocale'])
      ->getMock()
    ;
    $this->object->expects($this->once())->method('sanitizeLocale');
    $this->object->initTranslator($translator);
    $this->object->trans('id');
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testTransFailureHandling(): void
  {
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')
      ->willReturnCallback(function (): string {
        static $callCount = 0;
        ++$callCount;
        if (1 === $callCount) {
          throw new \Exception();
        }

        return 'en';
      })
    ;

    $this->object = $this->getMockBuilder(TranslatorAwareTraitTestClass::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['sanitizeLocale', 'getLocaleFallback'])
      ->getMock()
    ;
    $this->object->expects($this->once())->method('sanitizeLocale');
    $this->object->expects($this->once())->method('getLocaleFallback');
    $this->object->initTranslator($translator);
    $this->object->trans('id');
  }

  #[Group('unit')]
  #[DataProvider('provideSanitizeLocaleData')]
  public function testSanitizeLocale(?string $input, string $expected): void
  {
    $this->assertSame(
      $expected,
      $this->object->sanitizeLocale($input)
    );
  }

  public static function provideSanitizeLocaleData(): array
  {
    return [
      [null, 'en'],
      ['', 'en'],
      ['en_UK', 'en_UK'],
      ['en-UK', 'en_UK'],
      ['en-UK noise123424', 'en_UK'],
      ['de', 'de_DE'],
      ['de', 'de_DE'],
      ['de_DE-DE', 'de_DE'],
      ['de_De', 'de_DE'],
      ['de_AT', 'de_DE'],
      ['DE', 'de_DE'],
      ['eu-ES,eu;q=0.9,en;q=0.8', 'eu_ES'],
      ['pa', 'pa_IN'],
    ];
  }

  #[Group('integration')]
  #[DataProvider('provideTranslationFileLocales')]
  public function testEveryTranslationFileLocaleIsKept(string $locale): void
  {
    $this->assertSame($locale, $this->object->sanitizeLocale($locale));
    $this->assertSame($locale, $this->object->sanitizeLocale(str_replace('_', '-', $locale)));
    // A bare language code must not end up in English either.
    $language = explode('_', $locale)[0];
    $this->assertStringStartsWith($language.'_', $this->object->sanitizeLocale($language));
  }

  public static function provideTranslationFileLocales(): \Generator
  {
    foreach (glob(dirname(__DIR__, 5).'/translations/catroweb.*.yaml') ?: [] as $file) {
      $locale = explode('.', basename($file))[1];
      // The source language: a bare "en" becomes "en_UK", which falls back to it.
      if ('en' !== $locale) {
        yield $locale => [$locale];
      }
    }
  }

  #[Group('unit')]
  #[DataProvider('provideIsLocaleAValidLocaleWithUnderscoreData')]
  public function testIsLocaleAValidLocaleWithUnderscore(string $input, bool $expected): void
  {
    $this->assertSame(
      $expected,
      $this->object->isLocaleAValidLocaleWithUnderscore($input)
    );
  }

  public static function provideIsLocaleAValidLocaleWithUnderscoreData(): array
  {
    return [
      ['de_DE', true],
      ['kab_KAB', true],
      ['en-UK', false],
      ['', false],
      ['en_DE_DE', false],
      ['en_uk', true],
      ['en_', false],
      ['en', false],
    ];
  }

  #[Group('unit')]
  #[DataProvider('provideIsLocaleAValidTwoLetterLocaleData')]
  public function testIsLocaleAValidTwoLetterLocale(string $input, bool $expected): void
  {
    $this->assertSame(
      $expected,
      $this->object->isLocaleAValidTwoLetterLocale($input)
    );
  }

  public static function provideIsLocaleAValidTwoLetterLocaleData(): array
  {
    return [
      ['en-UK', false],
      ['', false],
      ['de_DE', false],
      ['EN', false],
      ['en1', false],
      ['en', true],
      ['kab', true],
    ];
  }

  #[Group('unit')]
  #[DataProvider('provideMapLocaleToLocaleWithUnderscoreData')]
  public function testMapLocaleToLocaleWithUnderscore(string $input, string $expected): void
  {
    $this->assertSame(
      $expected,
      $this->object->normalizeLocaleFormatToLocaleWithUnderscore($input)
    );
  }

  public static function provideMapLocaleToLocaleWithUnderscoreData(): array
  {
    return [
      'simple' => ['en-UK', 'en_UK'],
      'simple (2)' => ['de-AT', 'de_AT'],
    ];
  }

  #[Group('unit')]
  #[DataProvider('provideMapLocaleWithUnderscoreToTwoLetterCodeData')]
  public function testMapLocaleWithUnderscoreToTwoLetterCode(string $input, string $expected): void
  {
    $this->assertSame(
      $expected,
      $this->object->mapLocaleWithUnderscoreToTwoLetterCode($input)
    );
  }

  public static function provideMapLocaleWithUnderscoreToTwoLetterCodeData(): array
  {
    return [
      'simple' => ['en_UK', 'en'],
      'simple (2)' => ['de_AT', 'de'],
    ];
  }

  #[Group('unit')]
  #[DataProvider('provideMapTwoLetterCodeToLocaleWithUnderscoreData')]
  public function testMapTwoLetterCodeToLocaleWithUnderscore(string $input, string $expected): void
  {
    $this->assertSame(
      $expected,
      $this->object->mapTwoLetterCodeToLocaleWithUnderscore($input)
    );
  }

  public static function provideMapTwoLetterCodeToLocaleWithUnderscoreData(): array
  {
    return [
      'empty' => ['', 'en'],
      'invalid' => ['invalid', 'en'],
      'default' => ['de', 'de_DE'],
      'custom' => ['en', 'en_UK'],
      'custom (2)' => ['pt', 'pt_BR'],
    ];
  }
}
