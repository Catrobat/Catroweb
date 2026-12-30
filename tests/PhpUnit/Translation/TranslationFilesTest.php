<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Translation;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * Every locale must translate every English key, with the same placeholders.
 * A missing key silently falls back to English, which is how ~94 keys went untranslated in all locales.
 * See docs/contributor-guide/Translations.md.
 *
 * @internal
 */
#[CoversNothing]
class TranslationFilesTest extends TestCase
{
  private const string DIR = __DIR__.'/../../../translations/';

  #[DataProvider('locales')]
  public function testLocaleHasExactlyTheEnglishKeys(string $locale): void
  {
    $english = self::messages('en');
    $translated = self::messages($locale);

    $this->assertSame([], array_keys(array_diff_key($english, $translated)), "Keys missing in catroweb.{$locale}.yaml (add them, AI translation is fine)");
    $this->assertSame([], array_keys(array_diff_key($translated, $english)), "Keys in catroweb.{$locale}.yaml that catroweb.en.yaml no longer has");
  }

  #[DataProvider('locales')]
  public function testLocaleKeepsThePlaceholders(string $locale): void
  {
    $translated = self::messages($locale);
    $wrong = [];
    foreach (self::messages('en') as $key => $english) {
      if (isset($translated[$key]) && self::placeholders($english) !== self::placeholders($translated[$key])) {
        $wrong[] = $key;
      }
    }

    $this->assertSame([], $wrong, "Placeholders like %name% differ from English in catroweb.{$locale}.yaml");
  }

  /**
   * MyProfilePage.js splits project.deleteAccountConfirmation on newlines and maps indices 0..4
   * to the title, two warning paragraphs, confirm button, and cancel button.
   */
  #[DataProvider('locales')]
  public function testDeleteAccountConfirmationHasFiveEntries(string $locale): void
  {
    $english = self::messages('en')['project.deleteAccountConfirmation'] ?? '';
    $translated = self::messages($locale)['project.deleteAccountConfirmation'] ?? '';

    $englishLines = explode("\n", str_ends_with($english, "\n") ? substr($english, 0, -1) : $english);
    $translatedLines = explode("\n", str_ends_with($translated, "\n") ? substr($translated, 0, -1) : $translated);

    $this->assertCount(5, $englishLines, 'project.deleteAccountConfirmation in catroweb.en.yaml must have 5 lines');
    $this->assertCount(5, $translatedLines, "project.deleteAccountConfirmation in catroweb.{$locale}.yaml must have 5 lines");
    foreach ($translatedLines as $index => $line) {
      $this->assertNotSame('', trim($line), "Line {$index} of project.deleteAccountConfirmation in catroweb.{$locale}.yaml must not be empty");
    }
  }

  /**
   * @return array<string, array{string}>
   */
  public static function locales(): array
  {
    $locales = [];
    foreach (glob(self::DIR.'catroweb.*.yaml') ?: [] as $file) {
      $locale = substr(basename($file, '.yaml'), strlen('catroweb.'));
      if ('en' !== $locale) {
        $locales[$locale] = [$locale];
      }
    }

    return $locales;
  }

  /**
   * A key that English lacks is shown to the user as the raw key, in every locale.
   */
  public function testTemplatesOnlyUseKeysEnglishDefines(): void
  {
    $english = self::messages('en');
    $missing = [];
    foreach (new Finder()->files()->in(__DIR__.'/../../../templates')->name('*.twig') as $template) {
      preg_match_all('/([\'"])([A-Za-z0-9_]+(?:\.[A-Za-z0-9_-]+)+)\1\s*\|\s*trans\b/', $template->getContents(), $matches);
      foreach ($matches[2] as $key) {
        if (!isset($english[$key])) {
          $missing[$key] = $template->getRelativePathname();
        }
      }
    }

    $this->assertSame([], $missing, 'Translation keys used in templates but missing from catroweb.en.yaml (key => template)');
  }

  /**
   * The API answers with the raw key when English lacks it, e.g. for a rejected upload.
   * Only literal keys are checked: a key built at runtime ('prefix.'.$name) is skipped.
   */
  public function testPhpCodeOnlyUsesKeysEnglishDefines(): void
  {
    $english = self::messages('en');
    $missing = [];
    foreach (new Finder()->files()->in(__DIR__.'/../../../src')->name('*.php')->notPath('Api/OpenAPI') as $file) {
      preg_match_all('/(?:->(?:trans|__)|new InvalidCatrobatFileException)\(\s*\'([^\']+)\'\s*[,)]/', $file->getContents(), $matches);
      foreach ($matches[1] as $key) {
        if (!isset($english[$key])) {
          $missing[$key] = $file->getRelativePathname();
        }
      }
    }

    $this->assertSame([], $missing, 'Translation keys used in PHP code but missing from catroweb.en.yaml (key => file)');
  }

  /**
   * @return array<string, string>
   */
  private static function messages(string $locale): array
  {
    return self::flatten((array) Yaml::parseFile(self::DIR."catroweb.{$locale}.yaml"));
  }

  /**
   * @param array<array-key, mixed> $messages
   *
   * @return array<string, string>
   */
  private static function flatten(array $messages, string $prefix = ''): array
  {
    $flat = [];
    foreach ($messages as $key => $value) {
      $key = '' === $prefix ? (string) $key : $prefix.'.'.$key;
      if (is_array($value)) {
        $flat += self::flatten($value, $key);
      } else {
        $flat[$key] = is_scalar($value) ? (string) $value : '';
      }
    }

    return $flat;
  }

  /**
   * @return list<string>
   */
  private static function placeholders(string $message): array
  {
    preg_match_all('/%[A-Za-z_]+%/', $message, $matches);
    $placeholders = array_values(array_unique($matches[0]));
    sort($placeholders);

    return $placeholders;
  }
}
