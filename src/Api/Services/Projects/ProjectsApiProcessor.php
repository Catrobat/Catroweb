<?php

declare(strict_types=1);

namespace App\Api\Services\Projects;

use App\Api\Services\Base\AbstractApiProcessor;
use App\DB\Entity\Project\Project;
use App\DB\Entity\System\BackgroundJob;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\System\BackgroundJobRepository;
use App\DB\Enum\ContentType;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\Project\AddProjectRequest;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use App\Project\CatrobatFile\ExtractedFileRepository;
use App\Project\CatrobatFile\ProjectFileRepository;
use App\Project\CatrobatFile\ProjectZipReconstructor;
use App\Project\CodeView\CodeViewExportStore;
use App\Project\ProjectManager;
use App\Project\Upload\CompleteProjectUpload;
use App\Storage\ScreenshotRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use OpenAPI\Server\Model\UpdateProjectRequest;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBusInterface;

class ProjectsApiProcessor extends AbstractApiProcessor
{
  final public const int SERVER_ERROR_SAVE_XML = 1;

  final public const int SERVER_ERROR_SCREENSHOT = 2;

  public function __construct(private readonly ProjectManager $project_manager,
    private readonly EntityManagerInterface $entity_manager,
    private readonly ExtractedFileRepository $extracted_file_repository,
    private readonly ProjectFileRepository $file_repository,
    private readonly ScreenshotRepository $screenshot_repository,
    private readonly TextSanitizer $textSanitizer,
    private readonly BackgroundJobRepository $job_repository,
    private readonly MessageBusInterface $message_bus,
    private readonly AutoModerationService $auto_moderation,
    private readonly ?CodeViewExportStore $code_view_export_store = null,
    private readonly LockFactory $locks = new LockFactory(new InMemoryStore()))
  {
  }

  /**
   * @throws \Exception
   * @throws ORMException
   */
  public function addProject(AddProjectRequest $add_program_request): ?Project
  {
    return $this->project_manager->addProject($add_program_request);
  }

  public function saveProject(Project $project): void
  {
    $this->project_manager->save($project);
  }

  /**
   * Runs before validation: redaction can make a text longer, so the length limits are checked on what gets stored.
   */
  public function sanitizeUpdateRequest(UpdateProjectRequest $request): void
  {
    $request->setName($this->sanitizeText($request->getName(), ProjectsRequestValidator::MAX_NAME_LENGTH));
    $request->setDescription($this->sanitizeText($request->getDescription(), ProjectsRequestValidator::MAX_DESCRIPTION_LENGTH));
    $request->setCredits($this->sanitizeText($request->getCredits(), ProjectsRequestValidator::MAX_CREDITS_LENGTH));
  }

  private function sanitizeText(?string $text, int $max_length): ?string
  {
    if (null === $text || TextSanitizer::isTooLongToSanitize($text, $max_length)) {
      return $text;
    }

    return $this->textSanitizer->sanitize($text);
  }

  public function updateProject(Project $project, UpdateProjectRequest $request): bool|int
  {
    $project_touched = false;
    $text_touched = false;
    $xml_changed = false;
    $extracted_file_properties_before_update = [];
    $written_properties = [];

    if (!is_null($request->getName()) || !is_null($request->getDescription()) || !is_null($request->getCredits())) {
      $name = $request->getName();
      $description = $request->getDescription();
      $credits = $request->getCredits();

      $project_touched = true;
      $text_touched = true;

      if (!is_null($name)) {
        $project->setName($name);
      }

      if (!is_null($description)) {
        $project->setDescription($description);
      }

      if (!is_null($credits)) {
        $project->setCredits($credits);
      }

      $lock = $this->locks->createLock(ProjectZipReconstructor::lockName((string) $project->getId()));
      $lock->acquire(true);
      try {
        $extracted_file = $this->extracted_file_repository->loadProjectExtractedFile($project);
        if ($extracted_file instanceof ExtractedCatrobatFile) {
          if (!is_null($name) && $name !== $extracted_file->getName()) {
            $extracted_file_properties_before_update['name'] = $extracted_file->getName();
            $written_properties['name'] = $name;
            $extracted_file->setName($name);
            $xml_changed = true;
          }

          if (!is_null($description) && $description !== $extracted_file->getDescription()) {
            $extracted_file_properties_before_update['description'] = $extracted_file->getDescription();
            $written_properties['description'] = $description;
            $extracted_file->setDescription($description);
            $xml_changed = true;
          }

          if (!is_null($credits) && $credits !== $extracted_file->getNotesAndCredits()) {
            $extracted_file_properties_before_update['credits'] = $extracted_file->getNotesAndCredits();
            $written_properties['credits'] = $credits;
            $extracted_file->setNotesAndCredits($credits);
            $xml_changed = true;
          }

          if ($xml_changed) {
            try {
              $this->extracted_file_repository->saveProjectExtractedFile($extracted_file);
            } catch (\Exception) {
              return self::SERVER_ERROR_SAVE_XML;
            }

            $this->file_repository->deleteProjectZipFileIfExists((string) $project->getId());
          }
        }
      } finally {
        $lock->release();
      }
    }

    if (!is_null($request->isPrivate())) {
      $project->setPrivate($request->isPrivate());
      $project_touched = true;
    }

    $slug = $request->getSlug();
    if (!is_null($slug)) {
      $project->setSlug(ProjectsRequestValidator::normalizeSlug($slug));
      $project_touched = true;
    }

    if (!is_null($request->isNotForKids())) {
      if (2 !== $project->getNotForKids()) {
        $project->setNotForKids($request->isNotForKids() ? 1 : 0);
        $project_touched = true;
      }
    }

    if (!is_null($request->getScreenshot())) {
      try {
        $this->screenshot_repository->updateProjectAssets($request->getScreenshot(), $project->getId());
      } catch (\Exception) {
        if ([] !== $extracted_file_properties_before_update) {
          $lock = $this->locks->createLock(ProjectZipReconstructor::lockName((string) $project->getId()));
          $lock->acquire(true);
          try {
            $reloaded_file = $this->extracted_file_repository->loadProjectExtractedFile($project);
            if ($reloaded_file instanceof ExtractedCatrobatFile) {
              // Restore only fields that still hold what this request wrote, so concurrent edits are preserved.
              $restored = false;
              foreach ($extracted_file_properties_before_update as $key => $value) {
                switch ($key) {
                  case 'name':
                    if ($reloaded_file->getName() === ($written_properties['name'] ?? null)) {
                      $reloaded_file->setName($value);
                      $restored = true;
                    }
                    break;
                  case 'description':
                    if ($reloaded_file->getDescription() === ($written_properties['description'] ?? null)) {
                      $reloaded_file->setDescription($value);
                      $restored = true;
                    }
                    break;
                  case 'credits':
                    if ($reloaded_file->getNotesAndCredits() === ($written_properties['credits'] ?? null)) {
                      $reloaded_file->setNotesAndCredits($value);
                      $restored = true;
                    }
                    break;
                }
              }

              if ($restored) {
                try {
                  $reloaded_file->saveProjectXmlProperties();
                  $this->file_repository->deleteProjectZipFileIfExists((string) $project->getId());
                } catch (\Exception) {
                  // ignore
                }
              }
            }
          } finally {
            $lock->release();
          }
        }

        return self::SERVER_ERROR_SCREENSHOT;
      }
    }

    if ($project_touched) {
      $this->project_manager->save($project);
    }

    if ($xml_changed && null !== $this->code_view_export_store) {
      $this->code_view_export_store->queue($project);
    }

    $project_id = (string) $project->getId();
    if ($text_touched) {
      $this->auto_moderation->flagAgeSignal(ContentType::Project, $project_id, name: $project->getName(), description: $project->getDescription(), credits: $project->getCredits());
    }

    if (!is_null($request->getScreenshot())) {
      $this->auto_moderation->queueImageScan(ContentType::Project, $project_id);
    }

    return true;
  }

  /**
   * @throws ORMException
   */
  public function refreshUser(User $user): void
  {
    $this->entity_manager->refresh($user);
  }

  public function deleteProjectById(string $id, User $user): bool
  {
    if ('' === $id) {
      return false;
    }

    // Not getProjectByID(): it leaves out projects hidden by moderation, which their owner may still open and delete.
    $project = $this->project_manager->findProjectIfVisibleToCurrentUser($id);

    // An invisible project is already deleted.
    if (!$project instanceof Project || !$project->isVisible() || $project->getUser()?->getId() !== $user->getId()) {
      return false;
    }

    $this->project_manager->deleteProject($project);

    return true;
  }

  /** Queues the completion for the uploads worker; calling again while it is queued returns the same job. */
  public function queueUploadCompletion(string $upload_id, User $user, string $accept_language, ?string $ip): BackgroundJob
  {
    $job = $this->job_repository->findUnfinished(CompleteProjectUpload::JOB_TYPE, $upload_id);
    if (null !== $job) {
      return $job;
    }

    $job = new BackgroundJob(CompleteProjectUpload::JOB_TYPE, $upload_id, (string) $user->getId());
    $this->entity_manager->persist($job);
    $this->entity_manager->flush();
    $this->message_bus->dispatch(new CompleteProjectUpload($job->getId(), $upload_id, (string) $user->getId(), $accept_language, $ip));

    return $job;
  }
}
