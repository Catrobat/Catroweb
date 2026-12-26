<?php

declare(strict_types=1);

namespace App\Application\Twig;

use App\Admin\System\FeatureFlag\FeatureFlagManager;
use App\DB\Entity\Flavor;
use App\DB\EntityRepository\System\StatisticRepository;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Locales;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

#[Autoconfigure(tags: ['twig.extension'])]
class TwigExtension extends AbstractExtension
{
  /** Arabic, Persian, Hebrew, Pashto, Sindhi and Urdu */
  private const array RTL_LANGUAGES = ['ar', 'fa', 'he', 'ps', 'sd', 'ur'];

  public function __construct(
    private readonly RequestStack $request_stack,
    private readonly ParameterBagInterface $parameter_bag,
    #[Autowire('%kernel.project_dir%/translations')]
    private readonly string $catrobat_translation_dir,
    private readonly TranslatorInterface $translator,
    private readonly FeatureFlagManager $feature_flag_manager,
    private readonly StatisticRepository $statistic_repository,
  ) {
  }

  #[\Override]
  public function getFilters(): array
  {
    return [
      new TwigFilter('decamelize', $this->decamelizeFilter(...)),
      new TwigFilter('humanFriendlyNumber', $this->humanFriendlyNumberFilter(...)),
      new TwigFilter('language_tag', self::languageTag(...)),
    ];
  }

  public static function languageTag(string $locale): string
  {
    $tag = str_replace('_', '-', $locale);

    // The internal Kabyle locale has a placeholder region.
    return 0 === strcasecmp($tag, 'kab-KAB') ? 'kab' : $tag;
  }

  /**
   * @return string|string[]|null
   */
  public function decamelizeFilter(mixed $input): mixed
  {
    if (!is_string($input)) {
      return $input;
    }

    return preg_replace('#(?<!^)[A-Z]#', ' $0', $input);
  }

  public function humanFriendlyNumberFilter(mixed $input): bool|string
  {
    $user_locale = $this->request_stack->getCurrentRequest()?->getLocale() ?? 'en_US';
    $locale = str_replace(' ', '_', $user_locale);
    $locale = \Locale::canonicalize($locale) ?: 'en_US';

    return TwigExtension::humanFriendlyNumber($input, $this->translator, $locale);
  }

  public static function humanFriendlyNumber(mixed $input, TranslatorInterface $translator, mixed $user_locale): bool|string
  {
    if (!is_numeric($input)) {
      return $input ?? '0';
    }

    /** @var numeric-string $input is_numeric() above holds for its string form too */
    $input = (string) $input;

    if (!\is_string($user_locale) || !preg_match('/^[a-zA-Z]/', $user_locale)) {
      $user_locale = 'en_US';
    }

    $number_formatter = new \NumberFormatter($user_locale, \NumberFormatter::DECIMAL);

    // Handle large numbers (bigint) and normal numeric values
    if (bccomp($input, '1000000') >= 0) {
      // Divide by 1 million
      $formatted_number = bcdiv($input, '1000000', 1); // Result is a string

      // Convert the result to float for NumberFormatter::format
      $formatted_number = (float) $formatted_number;

      return $number_formatter->format($formatted_number).' '.
        $translator->trans('format.million_abbreviation', [], 'catroweb');
    }

    // For smaller numbers, convert the input to float
    $number_formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, 0);

    return $number_formatter->format((float) $input);
  }

  #[\Override]
  public function getFunctions(): array
  {
    return [
      new TwigFunction('countriesList', $this->getCountriesList(...)),
      new TwigFunction('isMobile', $this->isMobile(...)),
      new TwigFunction('getDatetimeAsString', $this->getDatetimeAsString(...)),
      new TwigFunction('isWebview', $this->isWebview(...)),
      new TwigFunction('isAndroid', $this->isAndroid(...)),
      new TwigFunction('isIOS', $this->isIOS(...)),
      new TwigFunction('checkCatrobatLanguage', $this->checkCatrobatLanguage(...)),
      new TwigFunction('getLanguageOptions', $this->getLanguageOptions(...)),
      new TwigFunction('flavor', $this->getFlavor(...)),
      new TwigFunction('theme', $this->getTheme(...)),
      new TwigFunction('themeAssets', $this->getFlavor(...)),
      new TwigFunction('getThemeDisplayName', $this->getThemeDisplayName(...)),
      new TwigFunction('assetExists', $this->assetExists(...)),
      new TwigFunction('assetFileExists', $this->assetFileExists(...)),
      new TwigFunction('isFeatureFlagEnabled', $this->isFeatureFlagEnabled(...)),
      new TwigFunction('getStatistics', $this->getStatistics(...)),
      new TwigFunction('textDirection', $this->textDirection(...)),
    ];
  }

  /**
   * The writing direction ('rtl' or 'ltr') of a locale such as 'ar', 'fa_IR' or 'he-IL'; defaults to the request's.
   */
  public function textDirection(?string $locale = null): string
  {
    $locale ??= $this->request_stack->getCurrentRequest()?->getLocale() ?? 'en';

    return \in_array(strtolower(substr($locale, 0, 2)), self::RTL_LANGUAGES, true) ? 'rtl' : 'ltr';
  }

  public function isFeatureFlagEnabled(string $featureFlag): bool
  {
    return $this->feature_flag_manager->isEnabled($featureFlag);
  }

  public function getName(): string
  {
    return 'app_extension';
  }

  /**
   * @return string[]
   */
  public function getCountriesList(): array
  {
    return Countries::getNames();
  }

  public function getLanguageOptions(): array
  {
    $path = $this->catrobat_translation_dir;
    $current_language = $this->request_stack->getCurrentRequest()?->getLocale() ?? 'en';

    $list = [];

    $finder = new Finder();
    $finder->files()
      ->in($path)
      ->sortByName()
    ;

    $available_locales = Locales::getNames();

    $shortNames = [];
    foreach ($finder as $translationFileName) {
      $shortName = $this->getShortLanguageNameFromFileName($translationFileName->getRelativePathname());
      $shortNames[] = $shortName;
    }

    foreach ($shortNames as $shortName) {
      if ('en_AU' === $shortName) {
        continue;
      }
      if ('en_CA' === $shortName) {
        continue;
      }
      // Is this locale available in Symfony?
      if (array_key_exists($shortName, $available_locales)) {
        $hl_locale_code = $shortName;
        $shortName = $this->handleSpecialShortNames($shortName);
        $locale_name = Locales::getName($shortName, $shortName);
        $locale_name = $this->handleSpecialLocales($locale_name, $shortName);
        $list[] = [
          $hl_locale_code, // We still need the full locale code for the automapping to work correctly
          $locale_name,
          0 === strcmp($current_language, $hl_locale_code),
        ];
      }
    }

    // Only a locale without its own option (en_US, en_AU) falls back to the option whose code it contains.
    if (!in_array(true, array_column($list, 2), true)) {
      return $this->setSelectedLanguage($list, $current_language);
    }

    return $list;
  }

  public function handleSpecialShortNames(string $shortName): string
  {
    return match ($shortName) {
      'fa_AF', 'fa_IR', 'pt_BR', 'pt_PT', 'zh_CN', 'zh_TW', 'en_GB' => $shortName,
      'en' => 'en_US',
      default => explode('_', $shortName)[0],
    };
  }

  public function handleSpecialLocales(string $locale, string $shortName): string
  {
    return match ($shortName) {
      'en_GB' => 'English (British)',
      'zh_CN' => '中文 (简化字)',
      'zh_TW' => '中文 (繁體字)',
      default => $locale,
    };
  }

  public function isMobile(): bool
  {
    return boolval(preg_match('/(Catrobat|Android|Windows Phone|iPad|iPhone)/', $this->getUserAgent()));
  }

  public function getDatetimeAsString(\DateTime $dateTime): string
  {
    return date('Y-m-d\TH:i:s\Z', $dateTime->getTimestamp());
  }

  public function isWebview(): bool
  {
    // Example Webview: $user_agent = "Catrobat/0.93 PocketCode/0.9.14 Platform/Android";
    return boolval(preg_match('/Catrobat/', $this->getUserAgent()))
      || $this->feature_flag_manager->isEnabled('force_webview');
  }

  public function isAndroid(): bool
  {
    return boolval(preg_match('/Android/', $this->getUserAgent()));
  }

  public function isIOS(): bool
  {
    return boolval(preg_match('/(iPad|iPhone)/', $this->getUserAgent()));
  }

  public function checkCatrobatLanguage(mixed $project_catrobat_language): bool
  {
    $user_agent = $this->getUserAgent();

    // Example Webview: $user_agent = "Catrobat/0.93 PocketCode/0.9.14 Platform/Android";
    if (str_contains($user_agent, 'Catrobat')) {
      $user_agent_array = explode('/', $user_agent);

      // $user_agent_array = [ "Catrobat", "0.93 PocketCode", 0.9.14 Platform", "Android" ];
      $catrobat_language_array = explode(' ', $user_agent_array[1] ?? '');
      // $catrobat_language_array = [ "0.93", "PocketCode" ];
      $catrobat_language = floatval($catrobat_language_array[0]);

      if ($catrobat_language < $project_catrobat_language) {
        return false;
      }
    }

    return true;
  }

  public function getFlavor(): string
  {
    $request = $this->request_stack->getCurrentRequest();

    /** @var string $defaultFlavor */
    $defaultFlavor = $this->parameter_bag->get('defaultFlavor');

    return $request?->attributes->get('flavor') ?? $defaultFlavor;
  }

  public function getTheme(): string
  {
    $request = $this->request_stack->getCurrentRequest();

    /** @var string $umbrellaTheme */
    $umbrellaTheme = $this->parameter_bag->get('umbrellaTheme');

    return $request?->attributes->get('theme') ?? $umbrellaTheme;
  }

  public function getThemeDisplayName(): string
  {
    return match ($this->getFlavor()) {
      Flavor::LUNA => 'Luna & Cat',
      Flavor::PHIROCODE => 'Phirocode',
      Flavor::CREATE_AT_SCHOOL => 'Create@School',
      Flavor::EMBROIDERY => 'Embroidery Designer',
      Flavor::ARDUINO => 'Arduino Code',
      default => 'Pocket Code',
    };
  }

  public function assetExists(string $filename): bool
  {
    $path = $this->getPublicFilenamePath($filename);

    return file_exists($path);
  }

  public function assetFileExists(string $filename): bool
  {
    $path = $this->getPublicFilenamePath($filename);

    return file_exists($path) && !is_dir($path);
  }

  protected function getPublicFilenamePath(string $filename): string
  {
    /** @var string $public_dir */
    $public_dir = $this->parameter_bag->get('catrobat.pubdir');
    $filename = rawurldecode($filename);

    return $public_dir.$filename;
  }

  private function setSelectedLanguage(array $languages, string $currentLanguage): array
  {
    $list = [];
    foreach ($languages as $language) {
      if (str_contains($currentLanguage, (string) $language[0])) {
        $language = [
          $language[0],
          $language[1],
          true,
        ];
      }

      $list[] = $language;
    }

    return $list;
  }

  private function getShortLanguageNameFromFileName(string $filename): string
  {
    $firstOccurrence = strpos($filename, '.') + 1;
    $lastOccurrence = strpos($filename, '.', $firstOccurrence);

    return substr($filename, $firstOccurrence, $lastOccurrence - $firstOccurrence);
  }

  private function getUserAgent(): string
  {
    return $this->request_stack->getCurrentRequest()?->headers->get('User-Agent') ?? '';
  }

  private function getStatistics(): array
  {
    $statistic = $this->statistic_repository->find(1);

    return [
      'projects' => $this->humanFriendlyNumberFilter($statistic?->getProjects()),
      'users' => $this->humanFriendlyNumberFilter($statistic?->getUsers()),
    ];
  }
}
