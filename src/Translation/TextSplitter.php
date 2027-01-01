<?php

declare(strict_types=1);

namespace App\Translation;

final class TextSplitter
{
  public const int MAX_CHUNK_BYTES = 900;

  /**
   * Splits text at paragraph, line, sentence, or whitespace boundaries into chunks of at most $max_bytes,
   * preserving the exact original separators so reassembling pieces restores paragraphs and line breaks.
   *
   * @return \Generator<int, array{string, string}> Text pieces and their original separators
   */
  public static function split(string $text, int $max_bytes = self::MAX_CHUNK_BYTES): \Generator
  {
    $offset = 0;
    $length = strlen($text);
    while ($length - $offset > $max_bytes) {
      $window = mb_strcut($text, $offset, $max_bytes, 'UTF-8');
      if (preg_match('/^(.*\S)(\s*\R+\s*).*$/su', $window, $match)) {
        [$piece, $separator] = [$match[1], $match[2]];
      } elseif (preg_match('/^(.*(?:[.!?](?=\s)|[。！？]))(\s*).*$/su', $window, $match)) {
        [$piece, $separator] = [$match[1], $match[2]];
      } elseif (preg_match('/^(.*\S)(\s+)\S*$/su', $window, $match)) {
        [$piece, $separator] = [$match[1], $match[2]];
      } else {
        [$piece, $separator] = [$window, ''];
      }
      yield [$piece, $separator];
      $offset += strlen($piece) + strlen($separator);
    }
    if ($offset < $length) {
      yield [substr($text, $offset), ''];
    }
  }
}
