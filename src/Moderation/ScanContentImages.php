<?php

declare(strict_types=1);

namespace App\Moderation;

/** Scans a project's or studio's images, or a user's avatar, for nudity; see ScanContentImagesHandler. */
final readonly class ScanContentImages
{
  /** @param int|null $attempt how often the scan was already put off; missing in messages queued before it existed */
  public function __construct(public string $content_type, public string $content_id, public ?int $attempt = null)
  {
  }
}
