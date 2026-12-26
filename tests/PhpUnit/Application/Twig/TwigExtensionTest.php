<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Twig;

use App\Admin\System\FeatureFlag\FeatureFlagManager;
use App\Application\Twig\TwigExtension;
use App\DB\EntityRepository\System\StatisticRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(TwigExtension::class)]
class TwigExtensionTest extends TestCase
{
  private string $translationPath;

  #[\Override]
  protected function setup(): void
  {
    parent::setUp();
    $this->translationPath = 'translations';
  }

  /**
   * @throws Exception
   */
  public function testLanguageOptions(): void
  {
    $short = 'de_DE';

    $TwigExtension = $this->createTwigExtension($short);
    $language_options = $TwigExtension->getLanguageOptions();

    // Currently we have over 64 languages and dialects
    $this->assertGreaterThanOrEqual(64, count($language_options));

    $this->assertFalse($this->inArray('Deutsch (Deutschland)', $language_options));
    $this->assertTrue($this->inArray('português (Brasil)', $language_options));
    $this->assertTrue($this->inArray('português (Portugal)', $language_options));
    $this->assertTrue($this->inArray('italiano', $language_options));
    $this->assertTrue($this->inArray('polski', $language_options));
    $this->assertTrue($this->inArray('English (United States)', $language_options));
    $this->assertTrue($this->inArray('English (British)', $language_options));
    $this->assertTrue($this->isSelected($short, $language_options));
  }

  /**
   * @throws Exception
   */
  public function testEnglishMustBeSelected(): void
  {
    $short = 'en_GB';
    $notShort = 'de';

    $appExtention = $this->createTwigExtension($short);
    $list = $appExtention->getLanguageOptions();

    $this->assertTrue($this->isSelected($short, $list));
    $this->assertFalse($this->isSelected($notShort, $list));
  }

  /**
   * @throws Exception
   */
  public function testGermanMustBeSelected(): void
  {
    $short = 'de_DE';
    $notShort = 'en_GB';

    $app_extension = $this->createTwigExtension($short);
    $list = $app_extension->getLanguageOptions();

    $this->assertTrue($this->isSelected($short, $list));
    $this->assertFalse($this->isSelected($notShort, $list));
  }

  /**
   * @throws Exception
   */
  #[DataProvider('provideSelectedLanguageData')]
  public function testSelectsExactlyOneLanguage(string $locale, string $selected): void
  {
    $list = $this->createTwigExtension($locale)->getLanguageOptions();

    $this->assertSame([$selected], array_column(array_filter($list, fn (array $option): bool => $option[2]), 0));
  }

  public static function provideSelectedLanguageData(): array
  {
    return [
      'British English' => ['en_GB', 'en_GB'],
      'German' => ['de_DE', 'de_DE'],
      'US English, which has no option of its own' => ['en_US', 'en'],
      'Australian English, which is not listed' => ['en_AU', 'en'],
    ];
  }

  /**
   * @throws Exception
   */
  public function portugueseBrazilMustBeSelected(): void
  {
    $short = 'pt_BR';
    $notShort = 'pt_PT';

    $app_extension = $this->createTwigExtension($short);
    $list = $app_extension->getLanguageOptions();

    $this->assertTrue($this->isSelected($short, $list));
    $this->assertFalse($this->isSelected($notShort, $list));
  }

  /**
   * @throws Exception
   */
  public function portuguesePortugalMustBeSelected(): void
  {
    $short = 'pt_PT';
    $notShort = 'pt_BR';

    $app_extension = $this->createTwigExtension($short);
    $list = $app_extension->getLanguageOptions();

    $this->assertTrue($this->isSelected($short, $list));
    $this->assertFalse($this->isSelected($notShort, $list));
  }

  public function testLanguageOptionsFallsBackToEnglishWithoutRequest(): void
  {
    $request_stack = $this->createMock(RequestStack::class);
    $request_stack->expects($this->once())->method('getCurrentRequest')->willReturn(null);

    $extension = new TwigExtension(
      $request_stack,
      $this->createStub(ParameterBag::class),
      $this->translationPath,
      $this->createStub(TranslatorInterface::class),
      $this->createStub(FeatureFlagManager::class),
      $this->createStub(StatisticRepository::class),
    );

    $list = $extension->getLanguageOptions();

    $this->assertTrue($this->isSelected('en', $list));
  }

  public function testHumanFriendlyNumberFilterFallsBackToEnglishWithoutRequest(): void
  {
    $request_stack = $this->createMock(RequestStack::class);
    $request_stack->expects($this->once())->method('getCurrentRequest')->willReturn(null);

    $extension = new TwigExtension(
      $request_stack,
      $this->createStub(ParameterBag::class),
      $this->translationPath,
      $this->createStub(TranslatorInterface::class),
      $this->createStub(FeatureFlagManager::class),
      $this->createStub(StatisticRepository::class),
    );

    $this->assertSame('1,234', $extension->humanFriendlyNumberFilter(1234));
  }

  #[DataProvider('provideTextDirectionData')]
  public function testTextDirection(?string $locale, string $request_locale, string $direction): void
  {
    $request = new Request();
    $request->setLocale($request_locale);
    $request_stack = new RequestStack();
    $request_stack->push($request);

    $extension = new TwigExtension(
      $request_stack,
      $this->createStub(ParameterBag::class),
      $this->translationPath,
      $this->createStub(TranslatorInterface::class),
      $this->createStub(FeatureFlagManager::class),
      $this->createStub(StatisticRepository::class),
    );

    $this->assertSame($direction, $extension->textDirection($locale));
  }

  public static function provideTextDirectionData(): array
  {
    return [
      'Arabic' => ['ar_SA', 'en', 'rtl'],
      'Persian (Iran)' => ['fa_IR', 'en', 'rtl'],
      'Persian (Afghanistan)' => ['fa_AF', 'en', 'rtl'],
      'Hebrew with a hyphen' => ['he-IL', 'en', 'rtl'],
      'Pashto' => ['ps_AF', 'en', 'rtl'],
      'Sindhi' => ['sd_PK', 'en', 'rtl'],
      'Urdu' => ['ur', 'en', 'rtl'],
      'German' => ['de_DE', 'ar', 'ltr'],
      'Hindi, which only looks similar to Urdu' => ['hi_IN', 'ar', 'ltr'],
      'Request locale by default' => [null, 'ar_SA', 'rtl'],
      'Request locale by default (left to right)' => [null, 'en_GB', 'ltr'],
    ];
  }

  public function testTextDirectionFallsBackToLeftToRightWithoutRequest(): void
  {
    $extension = new TwigExtension(
      new RequestStack(),
      $this->createStub(ParameterBag::class),
      $this->translationPath,
      $this->createStub(TranslatorInterface::class),
      $this->createStub(FeatureFlagManager::class),
      $this->createStub(StatisticRepository::class),
    );

    $this->assertSame('ltr', $extension->textDirection());
  }

  /**
   * @throws Exception
   * @throws Exception
   */
  private function mockRequestStack(string $locale): RequestStack&MockObject
  {
    $requestStack = $this->createMock(RequestStack::class);

    $request = $this->createMock(Request::class);

    $requestStack->expects($this->atLeastOnce())->method('getCurrentRequest')->willReturn($request);

    $request->expects($this->atLeastOnce())->method('getLocale')->willReturn($locale);

    return $requestStack;
  }

  /**
   * @throws Exception
   */
  private function createTwigExtension(string $locale): TwigExtension
  {
    $request_stack = $this->mockRequestStack($locale);
    $parameter_bag = $this->createStub(ParameterBag::class);
    $translator = $this->createStub(TranslatorInterface::class);
    $feature_flag_manager = $this->createStub(FeatureFlagManager::class);
    $statistics_repository = $this->createStub(StatisticRepository::class);

    return new TwigExtension(
      $request_stack,
      $parameter_bag,
      $this->translationPath,
      $translator,
      $feature_flag_manager,
      $statistics_repository
    );
  }

  private function inArray(string $needle, array $haystack): bool
  {
    return array_any($haystack, fn ($value): bool => 0 === strcmp($needle, (string) $value[1]));
  }

  private function isSelected(string $short, array $locales): bool
  {
    foreach ($locales as $value) {
      if (0 !== strcmp($short, (string) $value[0])) {
        continue;
      }
      if (!$value[2]) {
        continue;
      }

      return true;
    }

    return false;
  }
}
