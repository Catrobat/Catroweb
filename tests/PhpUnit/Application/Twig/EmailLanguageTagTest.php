<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Twig;

use App\Application\Twig\TwigExtension;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * @internal
 */
#[CoversNothing]
final class EmailLanguageTagTest extends TestCase
{
  #[DataProvider('localeProvider')]
  public function testEmailPreservesTheLanguageTag(?string $locale, string $expected): void
  {
    $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 4).'/templates'));
    $twig->addFilter(new TwigFilter('language_tag', TwigExtension::languageTag(...)));
    $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
    $twig->addFunction(new TwigFunction('asset', static fn (string $path): string => '/'.$path));
    $twig->addFunction(new TwigFunction('absolute_url', static fn (string $path): string => 'https://example.org'.$path));

    $html = $twig->render('Email/email.html.twig', [
      'app' => ['request' => null === $locale ? null : ['locale' => $locale]],
    ]);

    $this->assertStringContainsString('<html lang="'.$expected.'"', $html);
  }

  /**
   * @return array<string, array{?string, string}>
   */
  public static function localeProvider(): array
  {
    return [
      'no request' => [null, 'en'],
      'english' => ['en', 'en'],
      'regional' => ['pt_BR', 'pt-BR'],
      'script' => ['sr_Latn', 'sr-Latn'],
      'cherokee' => ['chr_US', 'chr-US'],
      'traditional chinese' => ['zh_TW', 'zh-TW'],
      'kabyle' => ['kab_KAB', 'kab'],
      'hyphenated kabyle' => ['kab-KAB', 'kab'],
    ];
  }
}
