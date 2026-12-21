<?php

declare(strict_types=1);

namespace App\Storage;

class FileHelper
{
  /**
   * @throws \Exception
   */
  public static function verifyDirectoryExists(?string $dir): void
  {
    if (null === $dir || !is_dir($dir)) {
      throw new \Exception($dir.' is not a valid directory');
    }
  }

  /**
   * @throws \Exception
   */
  public static function ensureDirectoryExists(?string $dir): void
  {
    if (null === $dir || '' === $dir) {
      throw new \Exception('Directory path must not be null or empty');
    }

    if (!is_dir($dir)) {
      if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new \Exception('Failed to create directory: '.$dir);
      }
    }
  }

  public static function copyDirectory(string $src, string $dst): void
  {
    $src = rtrim(str_replace('\\', '/', $src), '/');
    $dst = rtrim(str_replace('\\', '/', $dst), '/');

    if (!is_dir($src)) {
      throw new \RuntimeException('Source directory does not exist or is not a directory: '.$src);
    }

    if (!is_dir($dst)) {
      if (!mkdir($dst, 0777, true) && !is_dir($dst)) {
        throw new \RuntimeException('Could not create destination directory: '.$dst);
      }
    }

    $dir = opendir($src);
    if (false === $dir) {
      throw new \RuntimeException('Could not open directory: '.$src);
    }

    try {
      while (false !== ($file = readdir($dir))) {
        if ('.' === $file || '..' === $file) {
          continue;
        }

        $src_item = $src.'/'.$file;
        $dst_item = $dst.'/'.$file;

        if (is_dir($src_item)) {
          self::copyDirectory($src_item, $dst_item);
        } else {
          if (!copy($src_item, $dst_item)) {
            throw new \RuntimeException(sprintf('Failed to copy file from "%s" to "%s"', $src_item, $dst_item));
          }
        }
      }
    } finally {
      closedir($dir);
    }
  }

  public static function setDirectoryPermissionsRecursive(string $dir, int $mode): void
  {
    $dir = new \DirectoryIterator($dir);
    foreach ($dir as $file) {
      chmod($file->getPathname(), $mode);
      if (!$file->isDir()) {
        continue;
      }
      if ($file->isDot()) {
        continue;
      }
      FileHelper::setDirectoryPermissionsRecursive($file->getPathname(), $mode);
    }
  }

  public static function isDirectoryEmpty(string $directory_path): bool
  {
    if (!is_dir($directory_path)) {
      return true;
    }

    $iterator = new \FilesystemIterator($directory_path, \FilesystemIterator::SKIP_DOTS);

    return !$iterator->valid();
  }

  /**
   * @throws \Exception
   */
  public static function removeDirectory(string $directory_path, bool $force = false): void
  {
    self::verifyDirectoryCanBeCleared($directory_path);

    if (!is_dir($directory_path)) {
      return;
    }

    self::emptyDirectory($directory_path, $force);
    if ($force || self::isDirectoryEmpty($directory_path)) {
      rmdir($directory_path);
    }
  }

  /**
   * @throws \Exception
   */
  public static function emptyDirectory(string $directory_path, bool $force = false): void
  {
    self::verifyDirectoryCanBeCleared($directory_path);

    if (!is_dir($directory_path)) {
      return;
    }

    $files = scandir($directory_path);
    if (false === $files) {
      throw new \RuntimeException(sprintf('Failed to read directory "%s"', $directory_path));
    }

    foreach ($files as $file) {
      if ('.' !== $file && '..' !== $file) {
        if ('.gitignore' === $file && !$force) {
          continue; // Keep .gitignores if not forced!
        }

        if ('dir' === filetype($directory_path.DIRECTORY_SEPARATOR.$file)) {
          self::removeDirectory($directory_path.DIRECTORY_SEPARATOR.$file, $force);
        } else {
          unlink($directory_path.DIRECTORY_SEPARATOR.$file);
        }
      }
    }
  }

  public static function getTimestampParameter(string $filename): string
  {
    if (file_exists($filename)) {
      return '?t='.filemtime($filename);
    }

    return '';
  }

  /**
   * @throws \Exception
   */
  protected static function verifyDirectoryCanBeCleared(string $directory_path): void
  {
    foreach (self::getRemovableDirAllowList() as $allowedDir) {
      if (str_contains($directory_path, (string) $allowedDir)) {
        return;
      }
    }

    if (!str_contains($directory_path, '..')) {
      return;
    }

    throw new \Exception('Pretty sure you should not delete this!'.$directory_path);
  }

  protected static function getRemovableDirAllowList(): array
  {
    return [
      'tests/TestData',
      'public/resources',
      'var/log',
      'var/cache',
    ];
  }
}
