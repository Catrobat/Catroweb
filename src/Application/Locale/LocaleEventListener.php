<?php

declare(strict_types=1);

namespace App\Application\Locale;

use App\DB\Entity\FeaturedBanner;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

#[AsEventListener(event: KernelEvents::REQUEST, method: 'onKernelRequest', priority: 100)]
class LocaleEventListener
{
  /**
   * Request attribute: the visitor's own locale (lv, de_AT), also when the UI has no translation for it. For content
   * in the visitor's language: banners, custom and machine translations.
   */
  public const string VISITOR_LOCALE = 'visitor_locale';

  /** Old or alternative language codes browsers send. */
  private const array LANGUAGE_ALIASES = ['iw' => 'he', 'in' => 'id', 'nb' => 'no', 'nn' => 'no'];

  /**
   * @param string[] $ui_locales
   */
  public function __construct(
    #[Autowire('%catrobat.ui_locales%')]
    private readonly array $ui_locales,
  ) {
  }

  /**
   * The cookie and the header are user input, and ICU throws on a language it does not know: only a locale with a
   * translation file becomes the request's locale.
   */
  public function onKernelRequest(RequestEvent $event): void
  {
    $request = $event->getRequest();
    $wanted = $request->getLanguages();
    $cookie = (string) $request->cookies->get('hl');
    if (null !== $this->findUiLocale($cookie)) {
      array_unshift($wanted, $cookie);
    }

    $ui_locales = array_filter(array_map($this->findUiLocale(...), $wanted));
    $request->setLocale(array_first($ui_locales) ?? 'en');

    $visitor_locales = array_filter(array_map($this->normalizeVisitorLocale(...), $wanted));
    $request->attributes->set(self::VISITOR_LOCALE, array_first($visitor_locales) ?? 'en');
  }

  /** The locale itself, else the first one of its language (de_AT → de_DE). */
  private function findUiLocale(string $wanted): ?string
  {
    $wanted = str_replace('-', '_', $wanted);
    if (in_array($wanted, $this->ui_locales, true)) {
      return $wanted;
    }

    $language = strtolower(explode('_', $wanted)[0]);
    $language = self::LANGUAGE_ALIASES[$language] ?? $language;
    if ('zh' === $language) {
      return 1 === preg_match('/^zh_(Hant|TW|HK|MO)/i', $wanted) ? 'zh_TW' : 'zh_CN';
    }

    return array_find($this->ui_locales, static fn (string $locale): bool => explode('_', $locale)[0] === $language);
  }

  private function normalizeVisitorLocale(string $wanted): ?string
  {
    $locale = FeaturedBanner::normalizeLocale($wanted);

    // The script is lost (zh_Hant → zh), but Traditional and Simplified Chinese are separate translations.
    return 'zh' === $locale ? $this->findUiLocale($wanted) : $locale;
  }
}
