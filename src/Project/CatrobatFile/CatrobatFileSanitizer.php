<?php

declare(strict_types=1);

namespace App\Project\CatrobatFile;

use App\Moderation\TextSanitizer;
use Symfony\Component\Finder\Iterator\RecursiveDirectoryIterator;
use Symfony\Component\HttpFoundation\File\File;

class CatrobatFileSanitizer
{
  private const array SCREENSHOT_FILE_NAMES = ['screenshot.png', 'manual_screenshot.png', 'automatic_screenshot.png'];

  // Catroid keeps the name of an imported file, so both lists must allow no extension: recordings never have one.
  private const array IMAGE_EXTENSIONS = ['', 'png', 'jpg', 'jpeg', 'jfif', 'gif', 'webp', 'bmp', 'avif', 'heic', 'heif', 'svg'];

  private const array SOUND_EXTENSIONS = ['', 'wav', 'mp3', 'mpga', 'm4a', 'mp4', 'aac', 'ogg', 'oga', 'opus', 'flac', 'mid', 'midi', 'amr', '3gp', 'webm', 'bin'];

  private ?array $scenes = null;

  private ?array $image_paths = null;

  private ?array $sound_paths = null;

  private ?string $extracted_file_root_path = null;

  public function __construct(
    private readonly TextSanitizer $textSanitizer,
  ) {
  }

  public function sanitize(ExtractedCatrobatFile $extracted_file): void
  {
    $extracted_file->setName($this->textSanitizer->sanitize($extracted_file->getName()) ?? $extracted_file->getName());
    $extracted_file->setDescription($this->textSanitizer->sanitize($extracted_file->getDescription()) ?? $extracted_file->getDescription());
    $extracted_file->setNotesAndCredits($this->textSanitizer->sanitize($extracted_file->getNotesAndCredits()) ?? $extracted_file->getNotesAndCredits());

    $this->extracted_file_root_path = $extracted_file->getPath();
    $this->sound_paths = $extracted_file->getContainingSoundPaths();
    $this->image_paths = $extracted_file->getContainingImagePaths();
    $this->scenes = $this->getScenes($extracted_file);

    $files = new \RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($this->extracted_file_root_path, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($files as $file) {
      /** @var File $file */
      $filename = $file->getFilename();
      $filepath = $file->getRealPath();
      if (false === $filepath) {
        continue;
      }
      $relative_filepath = $this->getRelativePath($filepath);
      if (is_dir($filepath)) {
        if (!$this->isAValidDirectory($relative_filepath)) {
          $this->deleteDirectory($filepath);
        }

        continue;
      }

      if ($this->isTheOnlyCodeXmlFile($relative_filepath)) {
        continue;
      }
      if ($this->isTheOnlyPermissionsFile($relative_filepath)) {
        continue;
      }
      if ($this->isAValidImageFile($filename, $relative_filepath, $extracted_file)) {
        continue;
      }
      if ($this->isAValidSoundFile($filename, $relative_filepath, $extracted_file)) {
        continue;
      }
      if ($this->isAValidScreenshot($filename, $relative_filepath)) {
        continue;
      }

      unlink($filepath);
    }
  }

  private function isTheOnlyCodeXmlFile(string $relative_filepath): bool
  {
    // code.xml must only be found once in the root directory
    return '/code.xml' === $relative_filepath;
  }

  private function isTheOnlyPermissionsFile(string $relative_filepath): bool
  {
    // permissions.txt must only be found once in the root directory
    return '/permissions.txt' === $relative_filepath;
  }

  private function isAValidScreenshot(string $filename, string $relative_filepath): bool
  {
    // the app uploads multiple screenshots.
    // We only need one, however, we must leave them untouched for the apps to use
    if (!in_array($filename, self::SCREENSHOT_FILE_NAMES, true)) {
      return false;
    }

    if ($relative_filepath === '/'.$filename) {
      return true;
    }

    foreach ($this->scenes ?? [] as $scene) {
      if ($relative_filepath === '/'.$scene.'/'.$filename) {
        return true;
      }
    }

    return false;
  }

  private function isAValidDirectory(string $relative_filepath): bool
  {
    // The root directory can contain image and sound directories and a directory for every scene,
    // which again has its own image and sound directories.
    if (in_array($relative_filepath, ['/images', '/sounds'], true)) {
      return true;
    }

    foreach ($this->scenes ?? [] as $scene) {
      if (in_array($relative_filepath, ['/'.$scene, '/'.$scene.'/images', '/'.$scene.'/sounds'], true)) {
        return true;
      }
    }

    return false;
  }

  private function isAValidSoundFile(string $filename, string $relative_filepath, ExtractedCatrobatFile $extracted_file): bool
  {
    return $this->isAValidFile(self::SOUND_EXTENSIONS, $this->sound_paths ?? [], $filename, $relative_filepath, $extracted_file);
  }

  private function isAValidImageFile(string $filename, string $relative_filepath, ExtractedCatrobatFile $extracted_file): bool
  {
    return $this->isAValidFile(self::IMAGE_EXTENSIONS, $this->image_paths ?? [], $filename, $relative_filepath, $extracted_file);
  }

  /**
   * @param list<string>             $allowed_extensions
   * @param array<array-key, string> $paths_array
   */
  private function isAValidFile(array $allowed_extensions, array $paths_array, string $filename,
    string $relative_filepath, ExtractedCatrobatFile $extracted_file): bool
  {
    // Image and sound files must be mentioned in the code.xml and have an allowed extension.
    if (!in_array($this->getExtension($filename), $allowed_extensions, true)) {
      return false;
    }

    if (!$extracted_file->isFileMentionedInXml($filename)) {
      return false;
    }

    $normalized_relative = '/'.ltrim((string) str_replace('\\', '/', $relative_filepath), '/');

    foreach ($paths_array as $path) {
      $normalized_path = '/'.ltrim((string) str_replace('\\', '/', $this->getRelativePath($path)), '/');
      if ($normalized_path === $normalized_relative) {
        return true;
      }
    }

    return false;
  }

  private function getExtension(string $filename): string
  {
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

    // Imported names can contain a dot without having an extension, e.g. "flute (converter.com)".
    // Hidden files such as ".htaccess" are not excused by this.
    if (!str_starts_with($filename, '.') && 1 !== preg_match('/^[a-z0-9]{1,5}$/', $extension)) {
      return '';
    }

    return $extension;
  }

  /**
   * The folder names a scene can have: Catroid's encoded one (the scene "A: B" is stored as "A%3A B") and the plain name.
   *
   * @return list<string>
   */
  private function getScenes(ExtractedCatrobatFile $extracted_file): array
  {
    $names = $extracted_file->getProjectXmlProperties()->xpath('/program/scenes/scene/name');

    $folders = [];
    foreach (is_array($names) ? $names : [] as $name) {
      $folders[] = (string) $name;
      $folders[] = SceneFolderName::encode((string) $name);
    }

    return array_values(array_unique($folders));
  }

  private function getRelativePath(?string $filepath): string
  {
    if (null === $filepath || '' === $filepath) {
      return '';
    }

    $filepath = str_replace('\\', '/', $filepath);
    $root_path = rtrim(str_replace('\\', '/', (string) $this->extracted_file_root_path), '/');

    if ('' !== $root_path && str_starts_with($filepath, $root_path)) {
      $relative = substr($filepath, strlen($root_path));

      return str_starts_with($relative, '/') ? $relative : '/'.$relative;
    }

    $array = preg_split('@/@', $root_path, -1, PREG_SPLIT_NO_EMPTY);
    if (false === $array || [] === $array) {
      return str_starts_with($filepath, '/') ? $filepath : '/'.$filepath;
    }

    $needle = end($array);

    $relative_filepath = strstr($filepath, $needle);
    if (false === $relative_filepath) {
      return str_starts_with($filepath, '/') ? $filepath : '/'.$filepath;
    }

    if (str_starts_with($relative_filepath, $needle)) {
      $relative_filepath = substr($relative_filepath, strlen($needle));
    }

    return str_starts_with($relative_filepath, '/') ? $relative_filepath : '/'.$relative_filepath;
  }

  private function deleteDirectory(string $dir): bool
  {
    if (!file_exists($dir)) {
      return true;
    }

    if (!is_dir($dir)) {
      return unlink($dir);
    }

    $items = scandir($dir);
    if (false === $items) {
      return false;
    }

    foreach ($items as $item) {
      if ('.' === $item) {
        continue;
      }
      if ('..' === $item) {
        continue;
      }

      if (!$this->deleteDirectory($dir.DIRECTORY_SEPARATOR.$item)) {
        return false;
      }
    }

    return rmdir($dir);
  }
}
