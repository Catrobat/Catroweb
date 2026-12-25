<?php

declare(strict_types=1);

namespace App\Project\Controller;

use App\Project\CatrobatFile\ExtractedFileRepository;
use App\Project\ProjectManager;
use App\Project\ProtectedProjectFiles;
use App\Utils\RateLimitKey;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface as RateLimiterFactory;

#[AsController]
final class ProjectFilesController
{
  public function __construct(
    private readonly ProjectManager $project_manager,
    private readonly ExtractedFileRepository $extracted_files,
    private readonly ProtectedProjectFiles $files,
    private readonly RateLimiterFactory $downloadBurstLimiter,
  ) {
  }

  public function asset(Request $request, string $id, string $path): Response
  {
    $raw_path = explode('?', $request->getRequestUri(), 2)[0];
    // %25 is allowed: a scene folder name holds a literal "%" ("Level 1%3A Start"), sent as "Level%201%253A%20Start".
    // Symfony decodes the path once, so what stays is a plain "%" that is no separator and decodes no further.
    if (preg_match('/%(?:2f|00)/i', $raw_path)) {
      return $this->deny();
    }
    $project = $this->project_manager->findProjectIfVisibleToCurrentUser($id);
    if (null === $project) {
      return $this->deny();
    }
    // Extracted previews use the project-page policy, including its owner/admin exceptions.
    if (!is_dir($this->extracted_files->getBaseDir($id))) {
      // Reuse the archive download budget before guest-triggerable extraction work.
      $limit = $this->downloadBurstLimiter->create(RateLimitKey::forIp($request->getClientIp() ?? 'unknown'))->consume();
      if (!$limit->isAccepted()) {
        return new Response('', Response::HTTP_TOO_MANY_REQUESTS, [
          'Cache-Control' => 'private, no-store',
          'Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()),
        ]);
      }
      $this->extracted_files->loadProjectExtractedFile($project);
    }

    return $this->files->asset($id, $path) ?? $this->deny();
  }

  public function deny(): Response
  {
    return new Response('', Response::HTTP_NOT_FOUND, ['Cache-Control' => 'private, no-store']);
  }
}
