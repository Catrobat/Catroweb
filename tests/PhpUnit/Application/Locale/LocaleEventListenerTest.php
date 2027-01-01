<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Locale;

use App\Application\Locale\LocaleEventListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[CoversClass(LocaleEventListener::class)]
final class LocaleEventListenerTest extends KernelTestCase
{
  #[DataProvider('provideLocales')]
  public function testOnlyASupportedLocaleBecomesTheRequestLocale(?string $cookie, string $accept_language, string $expected): void
  {
    $this->assertSame($expected, $this->handle($cookie, $accept_language)->getLocale());
  }

  public static function provideLocales(): array
  {
    return [
      'language ICU rejects' => [null, 'syl-BD', 'en'],
      'next accepted language after an unsupported one' => [null, 'syl-BD,bn;q=0.8,en;q=0.5', 'bn_BD'],
      'supported region' => [null, 'pt-PT,pt;q=0.9', 'pt_PT'],
      'unsupported region' => [null, 'de-AT,en;q=0.5', 'de_DE'],
      'Traditional Chinese, Hong Kong' => [null, 'zh-HK', 'zh_TW'],
      'Traditional Chinese, Macao' => [null, 'zh-MO', 'zh_TW'],
      'Traditional Chinese' => [null, 'zh-Hant', 'zh_TW'],
      'Traditional Chinese, script and region' => [null, 'zh-Hant-HK', 'zh_TW'],
      'Chinese' => [null, 'zh', 'zh_CN'],
      'Chinese, China' => [null, 'zh-CN', 'zh_CN'],
      'Chinese, Singapore' => [null, 'zh-SG', 'zh_CN'],
      'Simplified Chinese' => [null, 'zh-Hans', 'zh_CN'],
      'Simplified Chinese in Taiwan' => [null, 'zh-Hans-TW', 'zh_CN'],
      'old code for Hebrew' => [null, 'iw-IL', 'he_IL'],
      'old code for Indonesian' => [null, 'in', 'id_ID'],
      'Norwegian Bokmål' => [null, 'nb-NO', 'no_NO'],
      'Norwegian Nynorsk' => [null, 'nn', 'no_NO'],
      'language only' => [null, 'pt', 'pt_BR'],
      'language with several scripts' => [null, 'sr', 'sr_Latn'],
      'three-letter language' => [null, 'kab', 'kab_KAB'],
      'US English' => [null, 'en-US,en;q=0.9,de;q=0.8', 'en'],
      'any language' => [null, '*', 'en'],
      'no header' => [null, '', 'en'],
      'cookie wins over the header' => ['zh_CN', 'de-DE', 'zh_CN'],
      'Traditional Chinese cookie' => ['zh_TW', 'zh-CN', 'zh_TW'],
      'cookie with a hyphen' => ['pt-BR', 'de-DE', 'pt_BR'],
      'cookie ICU rejects' => ['syl_BD', 'de-DE', 'de_DE'],
      'junk cookie' => ['../../x', '', 'en'],
      'empty cookie' => ['', 'fr-FR', 'fr_FR'],
    ];
  }

  #[DataProvider('provideVisitorLocales')]
  public function testKeepsTheVisitorsOwnLocale(?string $cookie, string $accept_language, string $expected): void
  {
    $this->assertSame($expected, $this->handle($cookie, $accept_language)->attributes->get(LocaleEventListener::VISITOR_LOCALE));
  }

  public static function provideVisitorLocales(): array
  {
    return [
      'language without a translation file' => [null, 'lv-LV,lv;q=0.9,en;q=0.8', 'lv_LV'],
      'region without a translation file' => [null, 'de-AT,de;q=0.9', 'de_AT'],
      'Traditional Chinese' => [null, 'zh-Hant', 'zh_TW'],
      'cookie wins over the header' => ['fr_FR', 'de-AT', 'fr_FR'],
      'empty cookie' => ['', 'lv', 'lv'],
      'unknown cookie' => ['xyz', 'lv', 'lv'],
      'junk cookie' => ['ä!', 'lv', 'lv'],
      'any language' => [null, '*', 'en'],
      'no header' => [null, '', 'en'],
    ];
  }

  public function testEveryUiLocaleWorksAsCookieAndIsKnownToIcu(): void
  {
    foreach (self::uiLocales() as $locale) {
      $this->assertSame($locale, $this->handle($locale, 'en-US')->getLocale());
      $this->assertNotFalse(new \NumberFormatter($locale, \NumberFormatter::DECIMAL)->format(1));
    }
  }

  private function handle(?string $cookie, string $accept_language): Request
  {
    $request = Request::create('/', cookies: null === $cookie ? [] : ['hl' => $cookie], server: ['HTTP_ACCEPT_LANGUAGE' => $accept_language]);
    $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    new LocaleEventListener(self::uiLocales())->onKernelRequest($event);

    return $request;
  }

  /**
   * @return string[]
   */
  private static function uiLocales(): array
  {
    self::bootKernel();
    $locales = self::getContainer()->getParameter('catrobat.ui_locales');
    self::assertIsArray($locales);
    self::assertContains('pt_BR', $locales);

    return $locales;
  }
}
