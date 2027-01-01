<?php

declare(strict_types=1);

namespace App\Project\CodeView;

use App\DB\Entity\Project\Project;
use App\Project\CatrobatFile\SceneFolderName;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The code view of a project (GET /projects/{id}/code): scenes > objects > scripts > bricks, each brick as the app
 * shows it, in the viewer's language. It comes from Catroid's own code through the player's code export
 * (CodeViewExportStore); this only puts in the translations and the URLs of looks and sounds.
 */
class CodeTreeBuilder
{
  public function __construct(
    private readonly CodeViewExportStore $store,
    private readonly CodeViewLocalizer $localizer,
    private readonly RequestStack $request_stack,
  ) {
  }

  /**
   * @return array{
   *   declarations: list<array{scope: string, kind: string, heading: string, items: list<array{name: string, key: string}>}>,
   *   scenes: list<array<string, mixed>>,
   * }
   *
   * @throws CodeTreeBuildException         when the project's code cannot be shown
   * @throws CodeExportUnavailableException when its code view cannot be made right now (try again)
   */
  public function buildCodeTree(Project $project, ?string $locale = null, ?string &$export_key = null): array
  {
    $snapshot = $this->store->snapshot($project);
    if (null === $snapshot) {
      throw new CodeTreeBuildException('Could not load project files');
    }
    $export = $snapshot['data'];
    if (isset($export['error']) || !is_array($export['scenes'] ?? null)) {
      throw new CodeTreeBuildException('Cannot show this project\'s code: '.(is_string($export['error'] ?? null) ? $export['error'] : 'no scenes'));
    }

    $export_key = CodeViewExportStore::translationKey($snapshot);
    $locale ??= $this->request_stack->getCurrentRequest()?->getLocale() ?? 'en';
    $files = $this->filesUrl((string) $project->getId());
    $in_scene_folders = (bool) ($export['files_in_scene_folders'] ?? true);
    ['by_id' => $symbols_by_id, 'by_scope' => $by_scope] = $this->indexSymbols($export['symbols'] ?? null);

    $sprite_index = 0;
    $scenes = [];
    foreach ($export['scenes'] as $scene) {
      if (!is_array($scene)) {
        continue;
      }
      $name = (string) ($scene['name'] ?? '');
      $base = $files.($in_scene_folders ? rawurlencode(SceneFolderName::encode($name)).'/' : '');
      $objects = [];
      foreach ($this->list($scene['objects'] ?? null) as $object) {
        $objects[] = $this->object($object, $base, $locale, $symbols_by_id, $by_scope, $sprite_index);
      }
      $scenes[] = [
        'name' => $this->localizer->localize($name, $locale),
        'objects' => $objects,
      ];
    }

    $project_declarations = $this->buildDeclarationGroups($by_scope, [
      ['project', 'variable', 'project', "\x01s:global_vars_headline\x02"],
      ['multiplayer', 'variable', 'multiplayer', "\x01s:multiplayer_vars_headline\x02"],
      ['project', 'list', 'project', "\x01s:global_lists_headline\x02"],
    ], $locale);

    return [
      'declarations' => $project_declarations,
      'scenes' => $scenes,
    ];
  }

  /**
   * @param array<string, mixed>                                                $object
   * @param array<string, array{kind: string, scope: string, name: string}>     $symbols_by_id
   * @param array<string, array<string, list<array{id: string, name: string}>>> $by_scope
   *
   * @return array<string, mixed>
   */
  private function object(array $object, string $base, string $locale, array $symbols_by_id, array $by_scope, int &$sprite_index): array
  {
    $owner = 'sprite-'.$sprite_index++;
    $declarations = $this->buildDeclarationGroups($by_scope, [
      [$owner, 'variable', 'local', "\x01s:local_vars_headline\x02"],
      [$owner, 'list', 'local', "\x01s:local_lists_headline\x02"],
    ], $locale);
    $group = $this->list($object['group'] ?? null);
    $children = null;
    if (isset($object['group'])) {
      $children = [];
      foreach ($group as $child) {
        $children[] = $this->object($child, $base, $locale, $symbols_by_id, $by_scope, $sprite_index);
      }
    }

    return [
      'name' => $this->localizer->localize((string) ($object['name'] ?? ''), $locale),
      'is_group' => isset($object['group']),
      'declarations' => $declarations,
      'scripts' => array_map(fn (array $script): array => $this->brick($script, $locale, $symbols_by_id), $this->list($object['scripts'] ?? null)),
      'looks' => $this->assets($this->list($object['looks'] ?? null), $base.'images/', $locale),
      'sounds' => $this->assets($this->list($object['sounds'] ?? null), $base.'sounds/', $locale),
      'children' => $children,
    ];
  }

  /**
   * @param list<array<string, mixed>> $assets
   *
   * @return list<array{name: string, url: string|null}>
   */
  private function assets(array $assets, string $base, string $locale): array
  {
    return array_map(fn (array $asset): array => [
      'name' => $this->localizer->localize((string) ($asset['name'] ?? ''), $locale),
      'url' => '' === (string) ($asset['file'] ?? '') ? null : $base.rawurlencode((string) $asset['file']),
    ], $assets);
  }

  /**
   * A script or brick: its parts, the bricks in it (a script's) and its sections (an if's else and end, a loop's end).
   * Also the docs' brick reference (DocsCatalog), whose bricks are written like the code export's.
   *
   * @param array<string, mixed>                                            $brick
   * @param array<string, array{kind: string, scope: string, name: string}> $symbols_by_id
   *
   * @return array<string, mixed>
   */
  public function brick(array $brick, string $locale, array $symbols_by_id = []): array
  {
    $out = [
      'type' => (string) ($brick['type'] ?? ''),
      'category' => (string) ($brick['category'] ?? 'unknown'),
      'commented_out' => (bool) ($brick['commented_out'] ?? false),
      'parts' => $this->parts($brick['parts'] ?? null, $locale, $symbols_by_id),
      'bricks' => null,
      'sections' => null,
    ];
    if (isset($brick['bricks'])) {
      $out['bricks'] = array_map(fn (array $b): array => $this->brick($b, $locale, $symbols_by_id), $this->list($brick['bricks']));
    }
    if (isset($brick['sections'])) {
      $out['sections'] = array_map(fn (array $section): array => [
        'parts' => $this->parts($section['parts'] ?? null, $locale, $symbols_by_id),
        'bricks' => array_map(fn (array $b): array => $this->brick($b, $locale, $symbols_by_id), $this->list($section['bricks'] ?? null)),
      ], $this->list($brick['sections']));
    }

    return $out;
  }

  /**
   * @param array<string, array{kind: string, scope: string, name: string}> $symbols_by_id
   *
   * @return list<array{kind: string, text: string, segments?: list<array<string, string>>}>
   */
  private function parts(mixed $parts, string $locale, array $symbols_by_id): array
  {
    return array_map(function (array $part) use ($locale, $symbols_by_id): array {
      $localized = [
        'kind' => in_array($part['kind'] ?? null, ['label', 'formula', 'choice'], true) ? $part['kind'] : 'label',
        'text' => $this->localizer->localize((string) ($part['text'] ?? ''), $locale),
      ];
      $segments = $this->list($part['segments'] ?? null);
      if ([] !== $segments) {
        $localized['segments'] = array_map(function (array $segment) use ($locale, $symbols_by_id): array {
          $kind = in_array($segment['kind'] ?? null, ['string', 'variable', 'list'], true) ? $segment['kind'] : 'formula';
          $text = (string) ($segment['text'] ?? '');
          // The catalog's default texts are markers ("Hello!"), so string segments are localized too. A project's own
          // strings almost never hold \x01 (XML 1.0 forbids it, only XML 1.1 allows it as &#x1;); one that does is
          // the uploader's own text shown to the viewer as a translated Catroid string, nothing more.
          $out = ['kind' => $kind, 'text' => $this->localizer->localize($text, $locale)];
          $key = CodeViewTranslationContent::key($segment);
          if (null !== $key) {
            $out['key'] = $key;
            if (in_array($kind, ['variable', 'list'], true) && isset($symbols_by_id[$key])) {
              $raw_scope = $symbols_by_id[$key]['scope'];
              $out['scope'] = $this->publicScope($raw_scope);
            }
          }

          return $out;
        }, $segments);
      }

      return $localized;
    }, $this->list($parts));
  }

  /**
   * @return array{
   *   by_id: array<string, array{kind: string, scope: string, name: string}>,
   *   by_scope: array<string, array<string, list<array{id: string, name: string}>>>,
   * }
   */
  private function indexSymbols(mixed $raw): array
  {
    $by_id = [];
    $by_scope = [];
    foreach ($this->list($raw) as $symbol) {
      $id = $symbol['id'] ?? null;
      $kind = $symbol['kind'] ?? null;
      $scope = $symbol['scope'] ?? null;
      $name = $symbol['name'] ?? null;
      if (!is_string($id) || !is_string($scope) || !is_string($name) || !in_array($kind, ['variable', 'list'], true)) {
        continue;
      }
      $by_id[$id] = ['kind' => $kind, 'scope' => $scope, 'name' => $name];
      $by_scope[$scope][$kind][] = ['id' => $id, 'name' => $name];
    }

    return ['by_id' => $by_id, 'by_scope' => $by_scope];
  }

  /**
   * @param array<string, array<string, list<array{id: string, name: string}>>> $by_scope
   * @param list<array{0: string, 1: string, 2: string, 3: string}>             $specs
   *
   * @return list<array{scope: string, kind: string, heading: string, items: list<array{name: string, key: string}>}>
   */
  private function buildDeclarationGroups(array $by_scope, array $specs, string $locale): array
  {
    $groups = [];
    foreach ($specs as [$raw_scope, $kind, $public_scope, $marker]) {
      $items = $by_scope[$raw_scope][$kind] ?? [];
      if ([] === $items) {
        continue;
      }
      $groups[] = [
        'scope' => $public_scope,
        'kind' => $kind,
        'heading' => $this->localizer->localize($marker, $locale),
        'items' => array_map(fn (array $item): array => [
          'name' => $this->localizer->localize($item['name'], $locale),
          'key' => $item['id'],
        ], $items),
      ];
    }

    return $groups;
  }

  private function publicScope(string $raw_scope): string
  {
    return 'project' === $raw_scope || 'multiplayer' === $raw_scope ? $raw_scope : 'local';
  }

  /**
   * @return list<array<string, mixed>>
   */
  private function list(mixed $value): array
  {
    return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
  }

  private function filesUrl(string $project_id): string
  {
    $base_url = trim($this->request_stack->getCurrentRequest()?->getBaseUrl() ?? '', '/');

    return '/'.('' === $base_url ? '' : $base_url.'/').'project-files/'.$project_id.'/assets/';
  }
}
