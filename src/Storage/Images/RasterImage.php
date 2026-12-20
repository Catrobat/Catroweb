<?php

declare(strict_types=1);

namespace App\Storage\Images;

/**
 * Decodes untrusted image bytes with ImageMagick, but only as a raster format.
 *
 * ImageMagick picks its coder from the content, not from the file name or the declared MIME type, and some
 * coders (MVG, MSL, SVG, TEXT, ...) read other files or run delegates. So the magic bytes, which are what
 * ImageMagick picks the coder by, must name an allowed raster format, and the size is checked on a ping before
 * the full decode. (Imagick::setFormat() would also pin the coder, but it sticks to the wand and changes the
 * format getImageBlob() writes later.)
 */
final class RasterImage
{
  final public const array FORMATS = ['png', 'jpeg', 'gif', 'webp', 'bmp'];

  /** The MIME types finfo reports for FORMATS: upload forms accept these, so read() won't refuse what they let through. */
  final public const array MIME_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp'];

  final public const int MAX_PIXELS = 4 * 2048 * 2048;

  private const int MAX_FRAMES = 100;

  /** The raster format the magic bytes name, or null. */
  public static function sniff(string $bytes): ?string
  {
    return match (true) {
      str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => 'png',
      str_starts_with($bytes, "\xFF\xD8\xFF") => 'jpeg',
      str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => 'gif',
      str_starts_with($bytes, 'RIFF') && 'WEBP' === substr($bytes, 8, 4) => 'webp',
      str_starts_with($bytes, 'BM') => 'bmp',
      default => null,
    };
  }

  /**
   * @param list<string> $formats
   *
   * @throws \ImagickException if the bytes are not an allowed raster image, too large, or broken
   */
  public static function read(string $bytes, array $formats = self::FORMATS): \Imagick
  {
    $format = self::sniff($bytes);
    if (null === $format || !in_array($format, $formats, true)) {
      throw new \ImagickException('Not an allowed raster image.');
    }

    \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 256 * 1024 * 1024);
    \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_AREA, self::MAX_PIXELS);

    $probe = new \Imagick();
    $probe->pingImageBlob($bytes);
    if ($probe->getNumberImages() > self::MAX_FRAMES) {
      throw new \ImagickException('Too many frames.');
    }

    foreach ($probe as $frame) {
      if ($frame->getImageWidth() * $frame->getImageHeight() > self::MAX_PIXELS) {
        throw new \ImagickException('Image dimensions too large.');
      }
    }

    $probe->clear();

    $image = new \Imagick();
    $image->readImageBlob($bytes);

    return $image;
  }

  /**
   * @param list<string> $formats
   *
   * @throws \ImagickException
   */
  public static function readFile(string $path, array $formats = self::FORMATS): \Imagick
  {
    $bytes = @file_get_contents($path);
    if (false === $bytes) {
      throw new \ImagickException('Cannot read '.$path);
    }

    return self::read($bytes, $formats);
  }
}
