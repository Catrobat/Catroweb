<?php

declare(strict_types=1);

namespace App\Project\CatrobatFile;

use App\Storage\FileHelper;
use Symfony\Component\Finder\Finder;

class CatrobatFileCompressor
{
  /**
   * @throws \Exception
   */
  public function compress(string $source, string $destination, string $archive_name): string
  {
    FileHelper::verifyDirectoryExists($source);

    $destination = rtrim($destination, '/\\');
    if (!is_dir($destination)) {
      if (!@mkdir($destination, 0777, true) && !is_dir($destination)) {
        throw new \RuntimeException(sprintf('Failed to create destination directory: %s', $destination));
      }
    }

    $filename = $archive_name.'.catrobat';
    $target_path = $destination.'/'.$filename;

    $archive = new \ZipArchive();
    $open_result = $archive->open($target_path, \ZipArchive::OVERWRITE | \ZipArchive::CREATE);
    if (true !== $open_result) {
      throw new \RuntimeException(sprintf('Cannot open zip archive at "%s", ZipArchive error code: %s', $target_path, (string) $open_result));
    }

    $finder = new Finder();
    $finder->in($source);

    foreach ($finder as $element) {
      $relative_path = str_replace('\\', '/', $element->getRelativePathname());
      if ($element->isDir()) {
        $archive->addEmptyDir($relative_path.'/');
      } elseif ($element->isFile()) {
        $real_path = $element->getRealPath();
        if (false !== $real_path) {
          $archive->addFile($real_path, $relative_path);
        }
      }
    }

    if (!$archive->close()) {
      if (file_exists($target_path)) {
        @unlink($target_path);
      }
      throw new \RuntimeException(sprintf('Failed to close and write zip archive to "%s"', $target_path));
    }

    return $target_path;
  }
}
