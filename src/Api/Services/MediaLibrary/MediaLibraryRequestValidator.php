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
}
