<?php

declare(strict_types=1);

namespace App\Api\Services\MediaLibrary;

use App\Api\Services\Base\AbstractRequestValidator;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class MediaLibraryRequestValidator extends AbstractRequestValidator
{
  /** The stored file's extension comes from the sniffed MIME type, never from the client's file name. */
  final public const array EXTENSIONS = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
    'image/svg+xml' => 'svg',
    'image/bmp' => 'bmp',
    'audio/mpeg' => 'mp3',
    'audio/mp3' => 'mp3',
    'audio/wav' => 'wav',
    'audio/ogg' => 'ogg',
    'audio/flac' => 'flac',
    'audio/aac' => 'aac',
    'audio/x-wav' => 'wav',
    'audio/x-m4a' => 'm4a',
  ];

  /** The lengths of the database columns. */
  private const int CATEGORY_NAME_MAX_LENGTH = 255;
  private const int ASSET_NAME_MAX_LENGTH = 300;
  private const int AUTHOR_MAX_LENGTH = 255;

  /**
   * @param string|null $name trimmed, null when the request leaves it unchanged
   */
  public function validateCategoryName(?string $name): array
  {
    return $this->validateName($name, self::CATEGORY_NAME_MAX_LENGTH);
  }

  /**
   * @param string|null $name trimmed, null when the request leaves it unchanged
   */
  public function validateAssetTexts(?string $name, ?string $author): array
  {
    $errors = $this->validateName($name, self::ASSET_NAME_MAX_LENGTH);

    if (null !== $author && mb_strlen($author) > self::AUTHOR_MAX_LENGTH) {
      $errors[] = 'Author is too long';
    }

    return $errors;
  }

  public function validateFile(UploadedFile $file, string $mime_type): array
  {
    $errors = [];
    $max_size = 10 * 1024 * 1024; // 10MB

    if ($file->getSize() > $max_size) {
      $errors[] = 'File size exceeds 10MB limit';
    }

    if (!isset(self::EXTENSIONS[$mime_type])) {
      $errors[] = sprintf('Invalid file type - %s', $mime_type);
    }

    return $errors;
  }

  private function validateName(?string $name, int $max_length): array
  {
    if ('' === $name) {
      return ['Name must not be blank'];
    }

    if (null !== $name && mb_strlen($name) > $max_length) {
      return ['Name is too long'];
    }

    return [];
  }
}
