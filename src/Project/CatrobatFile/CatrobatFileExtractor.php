<?php

declare(strict_types=1);

namespace App\Project\CatrobatFile;

use App\Storage\FileHelper;
use App\Utils\TimeUtils;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;

class CatrobatFileExtractor
{
  /** Keep within clamd MaxFileSize/MaxScanSize, or ClamAV only scans part of the upload. */
  final public const int MAX_TOTAL_SIZE = 300 * 1024 * 1024;

  private readonly string $extract_dir;

  /**
   * @throws \Exception
   */
  public function __construct(
    #[Autowire('%catrobat.file.extract.dir%')]
    string $extract_dir,
    #[Autowire('%catrobat.file.extract.path%')]
    private readonly string $extract_path,
    private readonly LoggerInterface $logger,
    private readonly int $max_total_size = self::MAX_TOTAL_SIZE,
  ) {
    FileHelper::verifyDirectoryExists($extract_dir);
    $this->extract_dir = $extract_dir;
  }

  /**
   * @throws \Exception
   */
  public function extract(File $file): ExtractedCatrobatFile
  {
    $temp_path = hash('md5', TimeUtils::getTimestamp().random_int(0, mt_getrandmax()));
    $full_extract_dir = $this->extract_dir.$temp_path.'/';
    $full_extract_path = $this->extract_path.$temp_path.'/';

    $zip = new \ZipArchive();
    $pathname = $file->getPathname();
    $res = $zip->open($pathname);

    if (true !== $res) {
      $this->logger->error('ZipArchive::open() failed', [
        'path' => $pathname,
        'error_code' => $res,
        'file_exists' => file_exists($pathname),
        'file_size' => file_exists($pathname) ? filesize($pathname) : null,
        'is_readable' => is_readable($pathname),
      ]);
      throw new InvalidCatrobatFileException('errors.file.invalid', 505);
    }

    $max_file_count = 5_000;
    $total_size = 0;
    $num_entries = $zip->numFiles;

    if ($num_entries > $max_file_count) {
      $zip->close();
      throw new InvalidCatrobatFileException('errors.file.too_many_files', 505, 'Too many files in archive');
    }

    for ($i = 0; $i < $num_entries; ++$i) {
      $stat = $zip->statIndex($i);
      if (false === $stat) {
        $zip->close();
        throw new InvalidCatrobatFileException('errors.file.invalid', 505, 'Cannot read archive entry');
      }

      $entry_name = $stat['name'];
      if (self::isUnsafeEntryName($entry_name)) {
        $zip->close();
        throw new InvalidCatrobatFileException('errors.file.invalid', 505, 'Path traversal detected');
      }

      $total_size += $stat['size'];
      if ($total_size > $this->max_total_size) {
        $zip->close();
        throw new InvalidCatrobatFileException('errors.file.too_large_unpacked', 505, 'Uncompressed size exceeds limit');
      }
    }

    try {
      $this->extractEntries($zip, $full_extract_dir);
    } catch (\Throwable $throwable) {
      new Filesystem()->remove($full_extract_dir);
      throw $throwable;
    } finally {
      $zip->close();
    }

    // Some Catrobat apps wrap project files in a subdirectory. If code.xml is not at the
    // root but exists inside a single subdirectory, promote that subdirectory to root.
    if (!file_exists($full_extract_dir.'code.xml')) {
      $entries = array_diff((array) scandir($full_extract_dir), ['.', '..']);
      if (1 === count($entries)) {
        $single_entry = reset($entries);
        $nested_dir = $full_extract_dir.$single_entry.'/';
        if (is_dir($nested_dir) && file_exists($nested_dir.'code.xml')) {
          $this->promoteDirectoryContents($nested_dir, $full_extract_dir);
        }
      }
    }

    return new ExtractedCatrobatFile($full_extract_dir, $full_extract_path, $temp_path);
  }

  /**
   * Counts the bytes actually written, not the sizes the archive declares: an entry can claim a few bytes and inflate
   * to gigabytes.
   *
   * @throws InvalidCatrobatFileException
   */
  private function extractEntries(\ZipArchive $zip, string $target_dir): void
  {
    $budget = $this->max_total_size;
    for ($i = 0; $i < $zip->numFiles; ++$i) {
      $path = $target_dir.$zip->getNameIndex($i);
      if (str_ends_with($path, '/')) {
        is_dir($path) || mkdir($path, 0o777, true);
        continue;
      }

      is_dir(dirname($path)) || mkdir(dirname($path), 0o777, true);
      $in = $zip->getStreamIndex($i);
      $out = fopen($path, 'w');
      $written = false === $in || false === $out ? false : stream_copy_to_stream($in, $out, $budget + 1);
      is_resource($in) && fclose($in);
      is_resource($out) && fclose($out);
      if (false === $written) {
        throw new InvalidCatrobatFileException('errors.file.invalid', 505, 'Failed to extract archive');
      }

      $budget -= $written;
      if ($budget < 0) {
        throw new InvalidCatrobatFileException('errors.file.too_large_unpacked', 505, 'Uncompressed size exceeds limit');
      }
    }
  }

  /**
   * An absolute path or a ".." path segment could write outside the extract directory.
   * Dots inside a name are fine: Catroid keeps the names of imported files, such as "Loading....png".
   */
  private static function isUnsafeEntryName(string $entry_name): bool
  {
    if (str_starts_with($entry_name, '/')) {
      return true;
    }

    return in_array('..', explode('/', str_replace('\\', '/', $entry_name)), true);
  }

  private function promoteDirectoryContents(string $nested_dir, string $target_dir): void
  {
    $items = array_diff((array) scandir($nested_dir), ['.', '..']);
    foreach ($items as $item) {
      rename($nested_dir.$item, $target_dir.$item);
    }
    rmdir($nested_dir);
  }

  public function getExtractDir(): string
  {
    return $this->extract_dir;
  }

  public function getExtractPath(): string
  {
    return $this->extract_path;
  }
}
