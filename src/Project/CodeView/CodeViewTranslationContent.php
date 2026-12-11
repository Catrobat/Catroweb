<?php

declare(strict_types=1);

namespace App\Project\CodeView;

final class CodeViewTranslationContent
{
  /** @param array<string, mixed> $segment */
  public static function key(array $segment): ?string
  {
    $source = $segment['source'] ?? null;
    if (!is_string($source) || '' === trim($source)) {
      return null;
    }

    $kind = $segment['kind'] ?? null;
    $symbol = $segment['symbol'] ?? null;
    if (in_array($kind, ['variable', 'list'], true) && is_string($symbol)) {
      return $symbol;
    }

    return 'string' === $kind ? hash('sha256', $source) : null;
  }

  /**
   * @param array<array-key, mixed> $export
   *
   * @return array<string, string> Translation key to source text, in project order
   */
  public static function texts(array $export, bool $include_names = true): array
  {
    $texts = [];
    foreach (self::segments($export) as $segment) {
      if (!$include_names && 'string' !== ($segment['kind'] ?? null)) {
        continue;
      }
      $key = self::key($segment);
      if (null !== $key) {
        $texts[$key] = (string) $segment['source'];
      }
    }

    if ($include_names && is_array($export['symbols'] ?? null)) {
      foreach ($export['symbols'] as $symbol) {
        if (!is_array($symbol)) {
          continue;
        }
        $id = $symbol['id'] ?? null;
        $kind = $symbol['kind'] ?? null;
        $name = $symbol['name'] ?? null;
        if (is_string($id) && in_array($kind, ['variable', 'list'], true) && is_string($name) && '' !== trim($name)) {
          $texts[$id] ??= $name;
        }
      }
    }

    return $texts;
  }

  /**
   * @param array<array-key, mixed> $node
   *
   * @return \Generator<int, array<string, mixed>>
   */
  private static function segments(array $node): \Generator
  {
    foreach ($node as $key => $value) {
      if (!is_array($value)) {
        continue;
      }
      if ('segments' === $key) {
        foreach ($value as $item) {
          if (is_array($item)) {
            yield $item;
          }
        }
      } else {
        yield from self::segments($value);
      }
    }
  }
}
