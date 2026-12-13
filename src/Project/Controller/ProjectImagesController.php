<?php

declare(strict_types=1);

namespace App\Project\Controller;

use App\Project\ProjectManager;
use App\Project\ProtectedProjectFileResponse;
use App\Storage\ScreenshotRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/** Screenshots and thumbnails of hidden projects; those of other projects are static files. */
#[AsController]
final class ProjectImagesController
{
  public function __construct(
    private readonly ProjectManager $project_manager,
    private readonly ScreenshotRepository $screenshot_repository,
  ) {
  }

  public function image(string $id, string $folder, string $filename): Response
  {
    $file = $this->project_manager->areImagesVisibleToCurrentUser($id)
      ? $this->screenshot_repository->findImage($id, $folder, $filename)
      : null;
    if (null === $file) {
      return new Response('', Response::HTTP_NOT_FOUND, ['Cache-Control' => 'private, no-store']);
    }

    // nginx has no internal location for this folder, so PHP always sends the file itself.
    return new ProtectedProjectFileResponse($file, '', 'image/'.pathinfo($file, PATHINFO_EXTENSION), allow_acceleration: false);
  }
}
