<?php

declare(strict_types=1);

namespace App\Project\CatrobatFile;

/**
 * The name of a scene's folder in a project: Catroid encodes the characters a file system rejects
 * (FileMetaDataExtractor.encodeSpecialCharsForFileSystem), so the scene "Level 1: Start" lives in "Level 1%3A Start".
 */
final class SceneFolderName
{
  /** A single pass over the name, so the "%" that an encoding introduces is never encoded again. */
  private const array ENCODED_CHARACTERS = [
    '%' => '%25',
    '"' => '%22',
    '/' => '%2F',
    ':' => '%3A',
    '<' => '%3C',
    '>' => '%3E',
    '?' => '%3F',
    '\\' => '%5C',
    '|' => '%7C',
    '*' => '%2A',
  ];

  public static function encode(string $scene_name): string
  {
    return match ($scene_name) {
      '.' => '%2E',
      '..' => '%2E%2E',
      default => strtr($scene_name, self::ENCODED_CHARACTERS),
    };
  }
}
