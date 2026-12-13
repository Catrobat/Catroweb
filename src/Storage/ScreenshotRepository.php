<?php

declare(strict_types=1);

namespace App\Storage;

use App\Storage\Images\ImageVariantGenerator;
use App\Storage\Images\ImageVariantLayout;
use App\Storage\Images\RasterImage;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

class ScreenshotRepository
{
  final public const string DEFAULT_SCREENSHOT = 'images/default/screenshot-card@1x.webp';

  final public const string DEFAULT_THUMBNAIL = 'images/default/thumbnail-card@1x.webp';

  /** The folders of a hidden project; also used in the links to its images. */
  final public const string SCREENSHOTS = 'screenshots';

  final public const string THUMBNAILS = 'thumbnails';

  private readonly string $thumbnail_dir;

  private readonly string $thumbnail_path;

  private readonly string $screenshot_dir;

  private readonly string $screenshot_path;

  /**
   * The images of hidden projects, outside the web root: `<id>/screenshots/` and `<id>/thumbnails/`, with the same file
   * names as the public ones. While `<id>/` exists, the project counts as hidden here.
   */
  private readonly string $hidden_dir;

  private readonly string $tmp_dir;

  private readonly string $extracted_project_dir;

  private readonly string $project_zip_dir;

  /**
   * @throws \Exception
   */
  private readonly LoggerInterface $logger;

  public function __construct(
    ParameterBagInterface $parameter_bag,
    private readonly ImageVariantGenerator $image_variant_generator,
    private readonly LockFactory $locks,
    ?LoggerInterface $logger = null,
  ) {
    $this->logger = $logger ?? new NullLogger();
    /** @var string $screenshot_dir */
    $screenshot_dir = $parameter_bag->get('catrobat.screenshot.dir');
    /** @var string $screenshot_path */
    $screenshot_path = $parameter_bag->get('catrobat.screenshot.path');
    /** @var string $thumbnail_dir */
    $thumbnail_dir = $parameter_bag->get('catrobat.thumbnail.dir');
    /** @var string $thumbnail_path */
    $thumbnail_path = $parameter_bag->get('catrobat.thumbnail.path');
    /** @var string $hidden_dir */
    $hidden_dir = $parameter_bag->get('catrobat.hidden_images.dir');
    /** @var string $tmp_dir */
    $tmp_dir = $parameter_bag->get('catrobat.upload.temp.dir');
    /** @var string $extracted_project_dir */
    $extracted_project_dir = $parameter_bag->get('catrobat.file.extract.dir');
    /** @var string $project_zip_dir */
    $project_zip_dir = $parameter_bag->get('catrobat.file.storage.dir');

    FileHelper::verifyDirectoryExists($screenshot_dir);
    FileHelper::verifyDirectoryExists($thumbnail_dir);
    FileHelper::verifyDirectoryExists($tmp_dir);
    FileHelper::verifyDirectoryExists($extracted_project_dir);
    FileHelper::verifyDirectoryExists($project_zip_dir);

    $this->screenshot_dir = $screenshot_dir;
    $this->thumbnail_dir = $thumbnail_dir;
    $this->hidden_dir = $hidden_dir; // made for the first hidden project
    $this->tmp_dir = $tmp_dir;
    $this->extracted_project_dir = $extracted_project_dir;
    $this->project_zip_dir = $project_zip_dir;

    $this->screenshot_path = $screenshot_path;
    $this->thumbnail_path = $thumbnail_path;
  }

  /**
   * @throws \ImagickException
   */
  public function saveProjectAssets(string $screenshot_filepath, string $id): void
  {
    $this->saveScreenshot($screenshot_filepath, $id);
    $this->saveThumbnail($screenshot_filepath, $id);
  }

  public function storeImageInTmp(string $image, string $id): void
  {
    $filesystem = new Filesystem();
    $tmp_file_path = $this->tmp_dir.$this->generateFileNameFromId($id);
    if ($filesystem->exists($tmp_file_path)) {
      unlink($tmp_file_path);
    }

    $filesystem->copy($image, $tmp_file_path);
  }

  /**
   * @throws \ImagickException
   */
  public function updateProjectAssets(string $image, string $id): void
  {
    $this->storeImageInTmp($image, $id);
    $tmp_file_path = $this->tmp_dir.$this->generateFileNameFromId($id);
    try {
      $this->saveScreenshot($tmp_file_path, $id);
      $this->saveThumbnail($tmp_file_path, $id);
    } finally {
      new Filesystem()->remove($tmp_file_path); // the folder is public
    }
  }

  /**
   * @throws \ImagickException
   */
  public function saveScreenshot(string $filepath, string $id): void
  {
    $screen = RasterImage::readFile($filepath);
    $this->oneAtATime($id, function () use ($screen, $filepath, $id): void {
      $this->saveImagickScreenshot($screen, $id);
      $this->overwriteOriginalScreenshot($screen, $id);
      $screen->clear();
      $screen->destroy();
      $this->generateScreenshotVariants($filepath, $id);
    });
  }

  /**
   * Takes the project's images off the web if it is hidden, and puts them back if it isn't. While it is hidden, images
   * saved for it go to the hidden folder too, and its links lead to ProjectImagesController, which only answers people
   * who may see them.
   *
   * @param callable(): bool $is_hidden only asked when it's this change's turn, because another one may have hidden or
   *                                    restored the project while this one waited
   *
   * @return bool whether there was an image to move
   */
  public function sync(string $id, callable $is_hidden): bool
  {
    return $this->oneAtATime($id, fn (): bool => $is_hidden() ? $this->hide($id) : $this->show($id));
  }

  public function isHidden(string $id): bool
  {
    return is_dir($this->hidden_dir.$id);
  }

  /**
   * The path of one of the project's images, wherever it is right now; null if there is no such image.
   */
  public function findImage(string $id, string $folder, string $filename): ?string
  {
    $dir = self::THUMBNAILS === $folder ? $this->getThumbnailDir($id) : $this->getScreenshotDir($id);

    return in_array($filename, $this->imageFilenames($id), true) && is_file($dir.$filename) ? $dir.$filename : null;
  }

  /**
   * The folder with this project's screenshot and its variants; without an id the public one.
   */
  public function getScreenshotDir(?string $id = null): string
  {
    return null !== $id && $this->isHidden($id) ? $this->hiddenDir($id, self::SCREENSHOTS) : $this->screenshot_dir;
  }

  public function getScreenshotPublicPath(string $id): string
  {
    return $this->isHidden($id) ? $this->hiddenPath($id, self::SCREENSHOTS) : $this->screenshot_path;
  }

  public function getThumbnailDir(string $id): string
  {
    return $this->isHidden($id) ? $this->hiddenDir($id, self::THUMBNAILS) : $this->thumbnail_dir;
  }

  public function getScreenshotVariantBasename(string $id): string
  {
    return 'screen_'.$id;
  }

  /**
   * Best-effort generation of the AVIF/WebP variant set next to the legacy
   * `screen_{id}.png`. Failures are non-fatal: the legacy PNG is the source
   * of truth and the URL builder returns null URLs for missing variants so
   * the client falls back to the placeholder.
   */
  private function generateScreenshotVariants(string $source_filepath, string $id): void
  {
    if (!is_file($source_filepath)) {
      return;
    }

    try {
      $this->image_variant_generator->generate(
        $source_filepath,
        $this->getScreenshotDir($id),
        $this->getScreenshotVariantBasename($id),
      );
    } catch (\Throwable $e) {
      // Legacy PNG is the source of truth, so variant failures aren't fatal —
      // but they're invisible without a log line when we go looking.
      $this->logger->warning('Screenshot variant generation failed for project {id}: {error}', [
        'id' => $id,
        'error' => $e->getMessage(),
        'exception' => $e,
      ]);
    }
  }

  public function getScreenshotWebPath(string $id): string
  {
    $filename = $this->getScreenshotDir($id).$this->generateFileNameFromId($id);
    if (file_exists($filename)) {
      return $this->getScreenshotPublicPath($id).$this->generateFileNameFromId($id).FileHelper::getTimestampParameter($filename);
    }

    return self::DEFAULT_SCREENSHOT;
  }

  public function getThumbnailWebPath(int|string $id): string
  {
    $id = (string) $id;
    $filename = $this->getThumbnailDir($id).$this->generateFileNameFromId($id);
    if (file_exists($filename)) {
      $path = $this->isHidden($id) ? $this->hiddenPath($id, self::THUMBNAILS) : $this->thumbnail_path;

      return $path.$this->generateFileNameFromId($id).FileHelper::getTimestampParameter($filename);
    }

    return self::DEFAULT_THUMBNAIL;
  }

  public function deleteThumbnail(string $id): void
  {
    $this->deleteImages($id, $this->thumbnail_dir, $this->hiddenDir($id, self::THUMBNAILS));
  }

  public function deleteScreenshot(string $id): void
  {
    $this->deleteImages($id, $this->screenshot_dir, $this->hiddenDir($id, self::SCREENSHOTS));
  }

  /**
   * @throws \ImagickException
   */
  public function saveProjectAssetsTemp(string $screenshot_filepath, string $id): void
  {
    $this->saveScreenshotTemp($screenshot_filepath, $id);
    $this->saveThumbnailTemp($screenshot_filepath, $id);
  }

  public function makeTempProjectAssetsPerm(string $id): void
  {
    $this->makeScreenshotPerm($id);
    $this->makeThumbnailPerm($id);
  }

  public function makeScreenshotPerm(string $id): void
  {
    $this->oneAtATime($id, function () use ($id): void {
      $filesystem = new Filesystem();
      $perm_path = $this->getScreenshotDir($id).$this->generateFileNameFromId($id);
      // true: copy() would otherwise keep an image that looks newer because show() has just put it back
      $filesystem->copy($this->tmp_dir.$this->generateFileNameFromId($id), $perm_path, true);
      unlink($this->tmp_dir.$this->generateFileNameFromId($id));
      $this->generateScreenshotVariants($perm_path, $id);
    });
  }

  public function makeThumbnailPerm(string $id): void
  {
    $this->oneAtATime($id, function () use ($id): void {
      $filesystem = new Filesystem();
      $filesystem->copy($this->tmp_dir.'thumb/'.$this->generateFileNameFromId($id), $this->getThumbnailDir($id).$this->generateFileNameFromId($id), true);
      unlink($this->tmp_dir.'thumb/'.$this->generateFileNameFromId($id));
    });
  }

  /**
   * @throws \ImagickException
   */
  public function saveScreenshotTemp(string $filepath, string $id): void
  {
    $screen = RasterImage::readFile($filepath);
    $screen->cropThumbnailImage(480, 480);

    $filename = $this->tmp_dir.$this->generateFileNameFromId($id);
    if (file_exists($filename)) {
      unlink($filename);
    }

    $screen->writeImage($filename);
    chmod($filename, 0777);
    $screen->clear();
    $screen->destroy();
  }

  /**
   * This function empties the tmp folder.
   * When this function is used while a user is
   * uploading a project you will kill the process.
   * So don't use it. It's for testing purposes.
   *
   * @throws \Exception
   */
  public function deleteTempFiles(): void
  {
    FileHelper::emptyDirectory($this->tmp_dir);
  }

  /**
   * @throws \ImagickException
   */
  public function saveThumbnail(string $filepath, string $id): void
  {
    $thumb = RasterImage::readFile($filepath);
    $thumb->cropThumbnailImage(80, 80);

    $this->oneAtATime($id, function () use ($thumb, $id): void {
      $filename = $this->getThumbnailDir($id).$this->generateFileNameFromId($id);
      if (file_exists($filename)) {
        unlink($filename);
      }

      $thumb->writeImage($filename);
      chmod($filename, 0777);
    });
    $thumb->clear();
    $thumb->destroy();
  }

  /**
   * Changes to the images of a project wait for each other. Otherwise an image could be saved to a folder that has just
   * been emptied, and a hidden project would have a public image again.
   *
   * @template T
   *
   * @param callable(): T $change
   *
   * @return T
   */
  private function oneAtATime(string $id, callable $change): mixed
  {
    // Lock files are never deleted, so the projects share 256 of them.
    $lock = $this->locks->createLock('project-images-'.substr(md5($id), 0, 2));
    $lock->acquire(true);
    try {
      return $change();
    } finally {
      $lock->release();
    }
  }

  private function hide(string $id): bool
  {
    $filesystem = new Filesystem();
    $filesystem->mkdir([$this->hiddenDir($id, self::SCREENSHOTS), $this->hiddenDir($id, self::THUMBNAILS)]);
    $moved = [
      ...$this->moveImages($id, $this->screenshot_dir, $this->hiddenDir($id, self::SCREENSHOTS)),
      ...$this->moveImages($id, $this->thumbnail_dir, $this->hiddenDir($id, self::THUMBNAILS)),
    ];
    // Left behind by earlier screenshot changes and failed uploads, in a public folder. A running upload needs its own.
    foreach ([$this->tmp_dir, $this->tmp_dir.'thumb/'] as $dir) {
      $copy = $dir.$this->generateFileNameFromId($id);
      if (is_file($copy) && filemtime($copy) < time() - 3600) {
        $filesystem->remove($copy);
      }
    }

    return [] !== $moved;
  }

  /**
   * The images get a new file time and so new links: a "not found" cached for the old ones doesn't last.
   */
  private function show(string $id): bool
  {
    $moved = [
      ...$this->moveImages($id, $this->hiddenDir($id, self::SCREENSHOTS), $this->screenshot_dir),
      ...$this->moveImages($id, $this->hiddenDir($id, self::THUMBNAILS), $this->thumbnail_dir),
    ];
    $filesystem = new Filesystem();
    $filesystem->touch($moved);
    $filesystem->remove($this->hidden_dir.$id);

    return [] !== $moved;
  }

  private function generateFileNameFromId(string $id): string
  {
    return 'screen_'.$id.'.png';
  }

  /**
   * @return list<string> the file names an image of this project can have, the same in every folder
   */
  private function imageFilenames(string $id): array
  {
    return [
      $this->generateFileNameFromId($id),
      ...array_column(ImageVariantLayout::allVariantFiles($this->getScreenshotVariantBasename($id)), 'filename'),
    ];
  }

  private function hiddenDir(string $id, string $folder): string
  {
    return $this->hidden_dir.$id.'/'.$folder.'/';
  }

  /** The start of the link, see the route protected_project_image. */
  private function hiddenPath(string $id, string $folder): string
  {
    return 'project-files/'.$id.'/images/'.$folder.'/';
  }

  /**
   * @return list<string> the new paths of the images that were there
   */
  private function moveImages(string $id, string $from, string $to): array
  {
    $filesystem = new Filesystem();
    $moved = [];
    foreach ($this->imageFilenames($id) as $filename) {
      if (is_file($from.$filename)) {
        $filesystem->rename($from.$filename, $to.$filename, true);
        $moved[] = $to.$filename;
      }
    }

    return $moved;
  }

  private function deleteImages(string $id, string $public_dir, string $hidden_dir): void
  {
    $this->oneAtATime($id, function () use ($id, $public_dir, $hidden_dir): void {
      $filesystem = new Filesystem();
      $filesystem->remove([
        ...array_map(static fn (string $filename): string => $public_dir.$filename, $this->imageFilenames($id)),
        $hidden_dir,
      ]);
      if ($this->isHidden($id) && FileHelper::isDirectoryEmpty($this->hidden_dir.$id)) {
        $filesystem->remove($this->hidden_dir.$id);
      }
    });
  }

  /**
   * @throws \ImagickException
   */
  private function saveThumbnailTemp(string $filepath, string $id): void
  {
    new Filesystem()->mkdir($this->tmp_dir.'thumb');
    $thumb = RasterImage::readFile($filepath);
    $thumb->cropThumbnailImage(80, 80);

    $filename = $this->tmp_dir.'thumb/'.$this->generateFileNameFromId($id);
    if (file_exists($filename)) {
      unlink($filename);
    }

    $thumb->writeImage($filename);
    chmod($filename, 0777);
    $thumb->clear();
    $thumb->destroy();
  }

  /**
   * @throws \ImagickException
   */
  private function saveImagickScreenshot(\Imagick $screen, string $id): void
  {
    $screen->cropThumbnailImage(480, 480);

    $filename = $this->getScreenshotDir($id).$this->generateFileNameFromId($id);
    if (file_exists($filename)) {
      unlink($filename);
    }

    $screen->writeImage($filename);
    chmod($filename, 0777);
  }

  /**
   * @throws \ImagickException
   */
  private function overwriteOriginalScreenshot(\Imagick $screen, string $id): void
  {
    $extractDir = $this->extracted_project_dir.$id;
    if (!is_dir($extractDir)) {
      $this->logger->warning('Skipping manual_screenshot.png update because extract directory is missing', [
        'project_id' => $id,
        'extract_dir' => $extractDir,
      ]);

      return;
    }

    $screen->cropThumbnailImage(480, 480);

    $filename = $extractDir.'/manual_screenshot.png';  // Apps use manual rather that automatic
    if (file_exists($filename)) {
      unlink($filename);
    }

    $screen->writeImage($filename);
    chmod($filename, 0777);
    $this->preventInvalidImagesInCacheZips($id);
  }

  private function preventInvalidImagesInCacheZips(string $id): void
  {
    $filename = $this->project_zip_dir.$id.'.catrobat'; // prevent invalid cached images
    if (file_exists($filename)) {
      unlink($filename);
    }
  }
}
