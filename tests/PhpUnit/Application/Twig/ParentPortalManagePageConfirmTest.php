<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Twig;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The confirm texts of templates/Security/ParentPortal/ManagePage.html.twig sit inside
 * an inline onsubmit handler: an apostrophe in a translation (Italian, Igbo) must not
 * end the JavaScript string, or the handler fails and the form is sent unconfirmed.
 *
 * @internal
 */
#[CoversNothing]
class ParentPortalManagePageConfirmTest extends TestCase
{
  #[DataProvider('localeProvider')]
  public function testConfirmHandlersAreValidJavaScriptStringLiterals(string $locale): void
  {
    $file = dirname(__DIR__, 4).'/translations/catroweb.'.$locale.'.yaml';
    $parent = Yaml::parseFile($file)['parent']['manage'];

    $document = new \DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">'.$this->render($parent), LIBXML_NOERROR);
    $forms = (new \DOMXPath($document))->query('//form[@onsubmit]');

    $this->assertInstanceOf(\DOMNodeList::class, $forms);
    $this->assertCount(2, $forms);
    $handlers = [];
    foreach ($forms as $form) {
      $this->assertInstanceOf(\DOMElement::class, $form);
      $handlers[] = $form->getAttribute('onsubmit');
    }

    $this->assertContains('return confirm('.json_encode($parent['revokeConfirm'], JSON_THROW_ON_ERROR).')', $handlers);
    $this->assertContains('return confirm('.json_encode($parent['deleteConfirm'], JSON_THROW_ON_ERROR).')', $handlers);
  }

  /**
   * @return array<string, array{string}>
   */
  public static function localeProvider(): array
  {
    return [
      'english' => ['en'],
      'italian (apostrophe)' => ['it_IT'],
      'igbo (apostrophe)' => ['ig_NG'],
    ];
  }

  /**
   * @param array<string, string> $parent
   */
  private function render(array $parent): string
  {
    $twig = new Environment(new ChainLoader([
      new ArrayLoader(['Layout/Base.html.twig' => '{% block body %}{% endblock %}']),
      new FilesystemLoader(dirname(__DIR__, 4).'/templates'),
    ]));
    $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $parent[substr($key, strlen('parent.manage.'))] ?? $key));
    $twig->addFunction(new TwigFunction('path', static fn (string $route): string => '/'.$route));
    $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => 'token'));
    $twig->addFunction(new TwigFunction('vite_entry_link_tags', static fn (string $entry): string => ''));

    $child = new class {
      public string $id = 'child-1';
      public string $username = 'ChildOne';
      public string $email = 'child@example.org';
      public string $consentStatus = 'granted';
      public ?\DateTimeInterface $createdAt = null;
    };

    return $twig->render('Security/ParentPortal/ManagePage.html.twig', [
      'app' => new class {
        /**
         * @return list<string>
         */
        public function flashes(string $type): array
        {
          return [];
        }
      },
      'children' => [$child],
      'parent_email' => 'parent@example.org',
    ]);
  }
}
