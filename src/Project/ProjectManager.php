<?php

declare(strict_types=1);

namespace App\Project;

use App\DB\Entity\Moderation\ContentModerationAction;
use App\DB\Entity\Moderation\ContentReport;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\ProjectDownloads;
use App\DB\Entity\Project\Special\SpecialProject;
use App\DB\Entity\Project\Tag;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Moderation\ContentModerationActionRepository;
use App\DB\EntityRepository\Moderation\ContentReportRepository;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\DB\EntityRepository\Project\Special\ExampleRepository;
use App\DB\EntityRepository\Project\Special\FeaturedRepository;
use App\DB\EntityRepository\Project\TagRepository;
use App\DB\Enum\ContentType;
use App\Project\CatrobatFile\CatrobatFileExtractor;
use App\Project\CatrobatFile\CatrobatFileSanitizer;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use App\Project\CatrobatFile\InvalidCatrobatFileException;
use App\Project\CatrobatFile\ProjectFileRepository;
use App\Project\CatrobatFile\ProjectZipReconstructor;
use App\Project\Event\ProjectAfterInsertEvent;
use App\Project\Event\ProjectBeforeInsertEvent;
use App\Project\Event\ProjectBeforePersistEvent;
use App\Project\Event\ProjectFilesStoredEvent;
use App\Security\Malware\MalwareScanner;
use App\Security\Malware\MalwareScanUnavailableException;
use App\Storage\Images\ImageVariantUrlBuilder;
use App\Storage\ScreenshotRepository;
use App\User\Notification\NotificationManager;
use App\Utils\RequestHelper;
use App\Utils\TimeUtils;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use OpenAPI\Server\Model\ImageVariants;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Security\Core\User\UserInterface;

class ProjectManager
{
  public function __construct(
    protected CatrobatFileExtractor $file_extractor,
    protected ProjectFileRepository $file_repository,
    protected ScreenshotRepository $screenshot_repository,
    protected EntityManagerInterface $entity_manager,
    protected ProjectRepository $project_repository,
    protected TagRepository $tag_repository,
    protected FeaturedRepository $featured_repository,
    protected ExampleRepository $example_repository,
    protected EventDispatcherInterface $event_dispatcher,
    private readonly LoggerInterface $logger,
    protected RequestHelper $request_helper,
    protected CatrobatFileSanitizer $file_sanitizer,
    protected NotificationManager $notification_service,
    protected Security $security,
    private readonly MalwareScanner $malware_scanner,
    private readonly ProjectDeduplicationService $deduplication_service,
    private readonly ImageVariantUrlBuilder $image_variant_url_builder,
    private readonly LockFactory $locks = new LockFactory(new InMemoryStore()),
  ) {
  }

  public function getProjectByID(string $id, bool $include_private = false): array
  {
    return array_values(array_filter(
      $this->project_repository->getProjectByID($id, $include_private, true),
      fn (Project $project): bool => !$this->isHiddenBecauseFilesAreMissing($project) && !$this->isHiddenBecauseDebugBuild($project)
    ));
  }

  /**
   * SHARE-70/SHARE-296: uploads from a debug build of the app stay out of public view. They are shown
   * to debug builds, in the dev env, and to their owner, who would otherwise lose track of them.
   */
  public function isHiddenBecauseDebugBuild(Project $project): bool
  {
    if (!$project->isDebugBuild() || $this->request_helper->isDebugBuildRequest() || 'dev' === $_ENV['APP_ENV']) {
      return false;
    }

    $user = $this->security->getUser();

    return !$user instanceof User || $project->getUser() !== $user;
  }

  /**
   * A project whose files were lost is only shown to its owner (so they know to re-upload it) and admins.
   */
  public function isHiddenBecauseFilesAreMissing(Project $project): bool
  {
    if (!$project->hasMissingFiles()) {
      return false;
    }

    $user = $this->security->getUser();
    if (!$user instanceof User) {
      return true;
    }

    return $project->getUser() !== $user && !$this->security->isGranted('ROLE_ADMIN');
  }

  /**
   * Minor users cannot see projects marked as not safe for kids, except their own.
   */
  public function isHiddenFromCurrentMinor(Project $project): bool
  {
    $user = $this->security->getUser();

    return $user instanceof User && $user->isMinor() && $project->getNotForKids() > 0 && $project->getUser() !== $user;
  }

  /**
   * Whether a list of $owner_id's projects must leave out not-for-kids projects for the current
   * user. Filtered in the query, so keyset paging (limit + 1) still sees whether more rows exist.
   */
  public function hidesNotForKidsOf(string $owner_id): bool
  {
    $minor_id = $this->getCurrentMinorId();

    return null !== $minor_id && $minor_id !== $owner_id;
  }

  /**
   * The current user's id if they are a minor, for list queries that must leave out other users'
   * not-for-kids projects.
   */
  public function getCurrentMinorId(): ?string
  {
    $user = $this->security->getUser();

    return $user instanceof User && $user->isMinor() ? $user->getId() : null;
  }

  /**
   * Special projects (e.g. the curated example projects) are not filtered, like in the API response manager.
   *
   * @template T
   *
   * @param array<T> $projects
   *
   * @return array<T>
   */
  public function filterNotSafeForMinors(array $projects): array
  {
    return array_values(array_filter($projects, fn (Project|SpecialProject $p): bool => !$p instanceof Project || !$this->isHiddenFromCurrentMinor($p)));
  }

  /**
   * Check visibility of the given project for the current user.
   */
  protected function isProjectVisibleForCurrentUser(Project $project): bool
  {
    /** @var User|null $user */
    $user = $this->security->getUser();
    if (null !== $user && $user->isSuperAdmin()) {
      return true;
    }

    if (!$project->isVisible() && !$this->featured_repository->isFeatured($project)) {
      return false;
    }

    // Auto-hidden projects (community moderation) are visible to the owner and admins
    if ($project->getAutoHidden()) {
      if (null === $user) {
        return false;
      }
      if ($project->getUser() === $user) {
        return true;
      }

      return $this->security->isGranted('ROLE_ADMIN');
    }

    if ($this->isHiddenFromCurrentMinor($project) || $this->isHiddenBecauseFilesAreMissing($project)) {
      return false;
    }

    // SHARE-49: Private projects are visible to everyone.
    return !$this->isHiddenBecauseDebugBuild($project);
  }

  /**
   * The images of a hidden project stay visible to its owner, even after deleting it, and to admins (appeals, moderation
   * queue, admin lists). Everyone else sees them if they may open the project page.
   */
  public function areImagesVisibleToCurrentUser(string $id): bool
  {
    $project = $this->find($id);
    if (null === $project) {
      return false;
    }

    return $this->isProjectReadableByCurrentUser($project)
      // Scoped admins whose project lists show hidden projects
      || $this->security->isGranted('ROLE_ADMIN_BLOCK_PROJECTS_OVERVIEW_ALL')
      || $this->security->isGranted('ROLE_ADMIN_BLOCK_PROJECTS_APPROVE_ALL');
  }

  /**
   * For what belongs to a project: whoever may open the project page, and also the owner and admins while the project is
   * hidden from everyone else.
   */
  private function isProjectReadableByCurrentUser(Project $project): bool
  {
    $user = $this->security->getUser();

    return (null !== $user && $project->getUser() === $user)
      || $this->security->isGranted('ROLE_ADMIN')
      || $this->isProjectVisibleForCurrentUser($project);
  }

  /*
   * Adds a new project and notifies all followers of the uploader about it, or updates an existing one.
   *
   * @throws Exception
   */
  /**
   * @throws ORMException
   */
  public function addProject(AddProjectRequest $request): ?Project
  {
    $file = $request->getProjectFile();

    $scan_result = $this->malware_scanner->scanFile($file->getPathname());
    if (!$scan_result->is_clean && !$scan_result->scan_performed) {
      // Fail closed, but as a server fault (ClamAV down or timed out), not as a verdict on the file.
      throw new MalwareScanUnavailableException('Malware scan could not run: '.$scan_result->error_message);
    }

    if (!$scan_result->is_clean) {
      $this->logger->error('Malware scan rejected upload', [
        'threat' => $scan_result->threat_name,
        'error' => $scan_result->error_message,
      ]);
      throw new InvalidCatrobatFileException('errors.file.malware', 422, $scan_result->threat_name ?? $scan_result->error_message ?? 'Malware detected');
    }

    $extracted_file = $this->file_extractor->extract($file);
    $staged_zip = null;
    try {
      // Before the database changes: a full disk must fail the upload while the project is still as it was.
      $staged_zip = $this->file_repository->stageProjectZipFile($file);

      return $this->addExtractedProject($request, $extracted_file, $staged_zip);
    } finally {
      // On success both have already moved to the project's own place; a rejected upload leaves nothing.
      new Filesystem()->remove(array_filter([$extracted_file->getPath(), $staged_zip]));
    }
  }

  /**
   * @throws ORMException
   */
  private function addExtractedProject(AddProjectRequest $request, ExtractedCatrobatFile $extracted_file, string $staged_zip): ?Project
  {
    $file = $request->getProjectFile();
    $this->file_sanitizer->sanitize($extracted_file);

    try {
      $event = $this->event_dispatcher->dispatch(new ProjectBeforeInsertEvent($extracted_file, $request->isRestore()));
    } catch (InvalidCatrobatFileException $invalidCatrobatFileException) {
      $this->logger->error('addProject failed with code: '.$invalidCatrobatFileException->getCode().' and message:'.$invalidCatrobatFileException->getMessage(), ['exception' => $invalidCatrobatFileException]);
      throw $invalidCatrobatFileException;
    }

    if ($event->isPropagationStopped()) {
      $this->logger->error('UploadError -> Propagation stopped');

      return null;
    }

    $old_project = $this->findProjectToUpdate($request, $extracted_file->getName());
    if (null !== $old_project) {
      $project = $old_project;
      $this->removeAllTags($project);
      // it's an update
      $project->incrementVersion();
    } else {
      $project = new Project();
      $project->setRemixRoot(true);
      $project->setVisible(true);
    }

    $project->setName($extracted_file->getName());
    $project->setDescription($extracted_file->getDescription());
    $project->setCredits($extracted_file->getNotesAndCredits());
    $project->setUser($request->getUser());
    $project->setCatrobatVersionName($extracted_file->getApplicationVersion());
    $project->setLanguageVersion($extracted_file->getLanguageVersion());
    // Background imports have no visitor IP; keep an existing upload's address in that case.
    if (null !== $request->getIp()) {
      $project->setUploadIp($request->getIp());
    }
    $project->setFilesize($file->getSize());
    $project->setApproved(false);
    $project->setUploadLanguage('en');
    if (!$request->isRestore()) {
      $project->setUploadedAt(TimeUtils::getDateTime());
    }
    $project->setRemixMigratedAt(null);
    $project->setFlavor($request->getFlavor());
    $project->setDebugBuild($extracted_file->isDebugBuild());
    // Not set to false: the apps never send it, and an update must not publish a private project.
    if ($request->isPrivate()) {
      $project->setPrivate(true);
    }
    if (null !== $request->getScratchId()) {
      $project->setScratchId($request->getScratchId());
    }

    $this->addTags($project, $extracted_file);

    // One transaction for the row and its screenshot (the before-persist listeners flush too): a failure rolls
    // back only what this upload wrote, so an update keeps the existing project.
    // ponytail: a replaced screenshot is not restored if promoting its thumbnail fails, back it up if that matters.
    $this->entity_manager->beginTransaction();
    try {
      $this->event_dispatcher->dispatch(new ProjectBeforePersistEvent($extracted_file, $project, $request->shouldPreserveFlavor()));
      $this->entity_manager->persist($project);
      $this->entity_manager->flush();
      $this->entity_manager->refresh($project);
      // Extensions are added via the ProjectExtensionListener!

      if (null !== $extracted_file->getScreenshotPath()) {
        $this->screenshot_repository->saveProjectAssetsTemp($extracted_file->getScreenshotPath(), $project->getId());
        $this->screenshot_repository->makeTempProjectAssetsPerm($project->getId());
      }

      $this->entity_manager->commit();
    } catch (\Throwable $throwable) {
      if ($this->entity_manager->getConnection()->isTransactionActive()) {
        $this->entity_manager->rollback();
      }

      if (!$this->entity_manager->isOpen()) {
        throw $throwable;
      }

      // Drop the rejected changes, so nothing flushed later in this request writes them.
      $this->entity_manager->clear();
      $this->logger->error('UploadError -> saving the screenshot failed!', ['exception' => $throwable]);
      $project_id = $project->getId();
      if (null === $old_project && null !== $project_id) {
        $this->screenshot_repository->deleteScreenshot($project_id);
        $this->screenshot_repository->deleteThumbnail($project_id);
      }

      return null;
    }

    $project_id = $project->getId() ?? throw new \RuntimeException('Project ID must not be null after persist');
    $filesystem = new Filesystem();
    $lock = $this->locks->createLock(ProjectZipReconstructor::lockName($project_id));
    $lock->acquire(true);
    try {
      $this->file_repository->publishStagedZipFile($staged_zip, $project_id);

      // A re-upload restores a project whose files were lost: show it again right away. The flush updates the
      // search index; the DQL update covers the detector flagging the row after this request loaded the entity.
      $project->setHasMissingFiles(false);
      $this->entity_manager->flush();
      $this->entity_manager->createQueryBuilder()
        ->update(Project::class, 'p')
        ->set('p.has_missing_files', ':false')
        ->where('p.id = :id')
        ->setParameter('false', false)
        ->setParameter('id', $project_id)
        ->getQuery()
        ->execute()
      ;

      $this->event_dispatcher->dispatch(new ProjectAfterInsertEvent($extracted_file, $project, $request->isRestore()));
      if (null === $old_project && !$request->isRestore()) {
        $this->notification_service->queueNewProjectNotifications($project);
      }
      // Deduplicate from this request's own extraction, before it moves into the shared extract dir: there, a
      // concurrent request finding the dir missing re-extracts the zip and swaps the dir under the running loop.
      try {
        if (null !== $old_project) {
          $this->deduplication_service->removeProjectMappings($project_id);
        }

        $this->deduplication_service->deduplicateProject($project, $extracted_file->getPath());
      } catch (\Throwable $e) {
        $this->logger->error('Asset deduplication failed (non-fatal)', [
          'project_id' => $project_id,
          'error' => $e->getMessage(),
          'exception' => $e,
        ]);
      }

      $compressed_file_directory = $this->file_extractor->getExtractDir().$project_id;
      if (is_dir($compressed_file_directory)) {
        $filesystem->remove($compressed_file_directory);
      }

      if (is_dir($extracted_file->getPath())) {
        $filesystem->rename($extracted_file->getPath(), $compressed_file_directory);
      }
    } finally {
      $lock->release();
    }

    $this->event_dispatcher->dispatch(new ProjectFilesStoredEvent($project));

    return $project;
  }

  /**
   * The uploader's project that this upload replaces, if any. Not a deleted one (visible = false): the upload would
   * stay hidden, and the nightly cleanup would remove it for good. A project hidden by moderation (auto_hidden) is
   * still updated and stays hidden, even if its owner deleted it.
   */
  private function findProjectToUpdate(AddProjectRequest $request, string $name): ?Project
  {
    // Restores and Scratch imports are no uploads by the owner and keep the row they ask for (scratch_id is unique).
    $include_deleted = $request->isRestore() || null !== $request->getScratchId();

    $project_id = $request->getProjectId();
    $project = null === $project_id ? null : $this->find($project_id);
    if (null !== $project
      && $project->getUser()?->getId() === $request->getUser()->getId()
      && ($include_deleted || $project->getVisible() || $project->getAutoHidden())) {
      return $project;
    }

    if ($include_deleted) {
      return $this->findOneByNameAndUser($name, $request->getUser());
    }

    // The database also matches similar names (other case, accents or emoji); only the same name is the same project.
    $namesakes = array_filter(
      $this->project_repository->findBy(['name' => $name, 'user' => $request->getUser()]),
      static fn (Project $project): bool => $project->getName() === $name
    );

    return array_find($namesakes, static fn (Project $project): bool => $project->getVisible())
      ?? array_find($namesakes, static fn (Project $project): bool => $project->getAutoHidden());
  }

  public function addTags(Project $project, ExtractedCatrobatFile $extracted_file): void
  {
    $tags = $extracted_file->getTags();

    if ([] !== $tags) {
      $i = 0;
      foreach ($tags as $tag) {
        /** @var Tag|null $db_tag */
        $db_tag = $this->tag_repository->findOneBy(['internal_title' => $tag]);

        if (null !== $db_tag) {
          $project->addTag($db_tag);
          ++$i;
        }

        if (3 === $i) {
          // Only 3 tags at once!
          break;
        }
      }
    }
  }

  public function removeAllTags(Project $project): void
  {
    $tags = $project->getTags();

    foreach ($tags as $tag) {
      $project->removeTag($tag);
    }
  }

  /**
   * @internal
   * ATTENTION! Internal use only! (no visible/private/debug check)
   *
   * Only the exact name: to the database, "Game" and "game", "Résumé" and "Resume", and any two emoji are the same
   */
  public function findOneByNameAndUser(string $project_name, UserInterface $user): ?Project
  {
    $namesakes = $this->project_repository->findBy(['name' => $project_name, 'user' => $user]);

    return array_find($namesakes, static fn (Project $project): bool => $project->getName() === $project_name);
  }

  /**
   * @internal
   * ATTENTION! Internal use only! (no visible/private/debug check)
   */
  public function findOneByName(string $project_name): ?Project
  {
    return $this->project_repository->findOneBy(['name' => $project_name]);
  }

  /**
   * @internal
   * ATTENTION! Internal use only! (no visible/private/debug check)
   */
  public function findOneByScratchId(int $scratch_id): ?Project
  {
    return $this->project_repository->findOneBy(['scratch_id' => $scratch_id]);
  }

  /**
   * @internal
   * ATTENTION! Internal use only! (no visible/private/debug check)
   */
  public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array
  {
    return $this->project_repository->findBy($criteria, $orderBy, $limit, $offset);
  }

  /**
   * @internal
   * ATTENTION! Internal use only! (no visible/private/debug check)
   */
  public function findAll(): array
  {
    return $this->project_repository->findAll();
  }

  /**
   * @internal
   * ATTENTION! Internal use only! (no visible/private/debug check)
   */
  public function find(string $id): ?Project
  {
    return $this->project_repository->find($id);
  }

  public function findProjectBySlug(string $slug): ?Project
  {
    return $this->project_repository->findOneBy(['slug' => strtolower($slug)]);
  }

  public function findProjectIfReadableByCurrentUser(string $id): ?Project
  {
    $project = $this->find($id);

    return null !== $project && $this->isProjectReadableByCurrentUser($project) ? $project : null;
  }

  public function findProjectIfVisibleToCurrentUser(?string $id): ?Project
  {
    if (null === $id) {
      return null;
    }

    /** @var Project|null $project */
    $project = $this->find($id);

    if (null === $project) {
      $this->logger->warning(sprintf('Project with `%s` can\'t be found.', $id));
    } elseif ($this->isProjectVisibleForCurrentUser($project)) {
      return $project;
    }

    return null;
  }

  public function getUserProjects(string $user_id, ?int $limit = 20, ?int $offset = 0, ?string $flavor = null, string $max_version = ''): array
  {
    return $this->project_repository->getUserProjectsIncludingPrivateOnes($user_id, $flavor, $max_version, $limit, $offset);
  }

  public function countUserProjects(string $user_id, ?string $flavor = null, string $max_version = ''): int
  {
    return $this->project_repository->countUserProjectsIncludingPrivateOnes($user_id, $flavor, $max_version);
  }

  public function getMoreProjectsFromUser(string $user_id, string $project_id, ?int $limit = 20, ?int $offset = 0, ?string $flavor = null, string $max_version = ''): array
  {
    return $this->project_repository->getMoreProjectsFromUser($user_id, $project_id, $flavor, $max_version, $limit, $offset);
  }

  public function getPublicUserProjects(string $user_id, ?int $limit = 20, ?int $offset = 0, ?string $flavor = null, string $max_version = ''): array
  {
    return $this->project_repository->getPublicUserProjects($user_id, $flavor, $max_version, $limit, $offset);
  }

  /**
   * Keyset cursor query for projects ordered by a given column.
   *
   * @return Project[]
   */
  public function getProjectsKeyset(string $order_by, ?string $flavor, string $max_version, int $limit, ?\DateTimeInterface $cursor_date = null, ?int $cursor_value = null, ?string $cursor_id = null, ?string $tag = null, ?string $extension = null): array
  {
    return $this->project_repository->getProjectsKeyset($flavor, $max_version, $limit, $order_by, $cursor_date, $cursor_value, $cursor_id, $this->getCurrentMinorId(), $tag, $extension);
  }

  /**
   * @return array<Project>
   */
  public function getFollowingProjectsKeyset(string $follower_id, ?string $flavor, string $max_version, int $limit, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null): array
  {
    return $this->project_repository->getFollowingProjectsKeyset($follower_id, $flavor, $max_version, $limit, $cursor_date, $cursor_id, $this->getCurrentMinorId());
  }

  /**
   * @return array{projects: list<Project>, liked_at: array<string, \DateTimeInterface>}
   */
  public function getLikedProjectsKeyset(string $user_id, ?string $flavor, string $max_version, int $limit, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null, ?string $tag = null, ?string $extension = null): array
  {
    return $this->project_repository->getLikedProjectsKeyset($user_id, $flavor, $max_version, $limit, $cursor_date, $cursor_id, $this->getCurrentMinorId(), $tag, $extension);
  }

  /**
   * @return Project[]
   */
  public function getProjectsUsingBrickKeyset(string $brick_type, int $limit, ?int $cursor_downloads = null, ?string $cursor_id = null): array
  {
    return $this->filterNotSafeForMinors(
      $this->project_repository->getProjectsUsingBrickKeyset($brick_type, $limit, $cursor_downloads, $cursor_id, $this->getCurrentMinorId())
    );
  }

  /**
   * @return Project[]
   */
  public function getPublicUserProjectsKeyset(string $user_id, ?string $flavor, string $max_version, int $limit, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null, bool $safe_for_kids_only = false): array
  {
    return $this->project_repository->getPublicUserProjectsKeyset($user_id, $flavor, $max_version, $limit, $cursor_date, $cursor_id, $safe_for_kids_only);
  }

  /**
   * @return Project[]
   */
  public function getUserProjectsKeyset(string $user_id, ?string $flavor, string $max_version, int $limit, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null, bool $safe_for_kids_only = false): array
  {
    return $this->project_repository->getUserProjectsKeyset($user_id, $flavor, $max_version, $limit, $cursor_date, $cursor_id, $safe_for_kids_only);
  }

  /**
   * @return Project[]
   */
  public function getMoreProjectsFromUserKeyset(string $user_id, string $exclude_project_id, ?string $flavor, string $max_version, int $limit, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null): array
  {
    return $this->project_repository->getMoreProjectsFromUserKeyset($user_id, $exclude_project_id, $flavor, $max_version, $limit, $cursor_date, $cursor_id, $this->getCurrentMinorId());
  }

  /**
   * @param list<string> $extra_excluded_project_ids
   *
   * @return array{projects: list<Project>, scores: array<string, int>}
   */
  public function getSimilarProjectsKeyset(
    string $source_project_id,
    ?string $exclude_user_id,
    ?string $flavor,
    string $max_version,
    int $limit,
    ?int $cursor_score = null,
    ?int $cursor_downloads = null,
    ?string $cursor_id = null,
    array $extra_excluded_project_ids = [],
  ): array {
    return $this->project_repository->findSimilarProjectsKeyset(
      $source_project_id,
      $exclude_user_id,
      $flavor,
      $max_version,
      $limit,
      $cursor_score,
      $cursor_downloads,
      $cursor_id,
      $this->getCurrentMinorId(),
      $extra_excluded_project_ids,
    );
  }

  /**
   * As many as the user's project list shows the current user.
   */
  public function countUserProjectsVisibleToCurrentUser(string $user_id): int
  {
    $viewer = $this->security->getUser();

    return $viewer instanceof User && $viewer->getId() === $user_id
      ? $this->countUserProjects($user_id)
      : $this->project_repository->countPublicUserProjects($user_id, minor_id: $this->getCurrentMinorId());
  }

  public function getRecentProjects(?string $flavor = null, int $limit = 20, int $offset = 0, string $max_version = ''): array
  {
    return $this->project_repository->getProjects($flavor, $max_version, $limit, $offset, 'uploaded_at');
  }

  public function getMostViewedProjects(?string $flavor = null, int $limit = 20, int $offset = 0, string $max_version = ''): array
  {
    return $this->project_repository->getProjects($flavor, $max_version, $limit, $offset, 'views');
  }

  public function getExampleProjects(?string $flavor = null, ?int $limit = null, int $offset = 0, string $max_version = ''): array
  {
    return $this->example_repository->getExampleProjects(
      $this->request_helper->isDebugBuildRequest(), $flavor, $limit, $offset, null, $max_version, $this->getCurrentMinorId()
    );
  }

  public function getExampleProjectsCount(?string $flavor = null, string $max_version = ''): int
  {
    return $this->example_repository->getExampleProjectsCount(
      $this->request_helper->isDebugBuildRequest(), $flavor, $max_version, $this->getCurrentMinorId()
    );
  }

  public function getScratchRemixesProjects(?string $flavor = null, int $limit = 20, int $offset = 0, string $max_version = ''): array
  {
    return $this->project_repository->getScratchRemixProjects($flavor, $max_version, $limit, $offset, $this->getCurrentMinorId());
  }

  public function getScratchRemixesProjectsCount(?string $flavor = null, string $max_version = ''): int
  {
    return $this->project_repository->countScratchRemixProjects($flavor, $max_version);
  }

  public function getMostDownloadedProjects(?string $flavor = null, int $limit = 20, int $offset = 0, string $max_version = ''): array
  {
    return $this->project_repository->getProjects($flavor, $max_version, $limit, $offset, 'downloads');
  }

  private function getTrendingProjects(?string $flavor = null, int $limit = 20, int $offset = 0, string $max_version = ''): array
  {
    return $this->project_repository->getTrendingProjects($flavor, $max_version, $limit, $offset, 'downloads', 'DESC', $this->getCurrentMinorId());
  }

  public function getRandomProjects(?string $flavor = null, int $limit = 20, int $offset = 0, string $max_version = ''): array
  {
    return $this->project_repository->getProjects($flavor, $max_version, $limit, $offset, 'rand', 'DESC', $this->getCurrentMinorId());
  }

  public function countProjects(?string $flavor = null, string $max_version = ''): int
  {
    return $this->project_repository->countProjects($flavor, $max_version);
  }

  public function save(Project $project, ?ProjectDownloads $downloads = null): void
  {
    $this->entity_manager->persist($project);
    if (!is_null($downloads)) {
      $this->entity_manager->persist($downloads);
    }

    $this->entity_manager->flush();
  }

  /**
   * Responsive screenshot variants for the given project. Returns null when
   * neither legacy PNG nor the variant set exists yet (e.g. a brand-new
   * project before the first upload completes).
   */
  public function getScreenshotVariants(string $id): ?ImageVariants
  {
    if ('' === $id) {
      return null;
    }

    return $this->image_variant_url_builder->build(
      $this->screenshot_repository->getScreenshotDir($id),
      $this->screenshot_repository->getScreenshotPublicPath($id),
      $this->screenshot_repository->getScreenshotVariantBasename($id),
    );
  }

  public function getProjects(string $category, string $max_version = '',
    int $limit = 20, int $offset = 0, ?string $flavor = null): array
  {
    return match ($category) {
      'recent' => $this->getRecentProjects($flavor, $limit, $offset, $max_version),
      'random' => $this->getRandomProjects($flavor, $limit, $offset, $max_version),
      'most_viewed' => $this->getMostViewedProjects($flavor, $limit, $offset, $max_version),
      'most_downloaded' => $this->getMostDownloadedProjects($flavor, $limit, $offset, $max_version),
      'example' => $this->getExampleProjects($flavor, $limit, $offset, $max_version),
      'scratch' => $this->getScratchRemixesProjects($flavor, $limit, $offset, $max_version),
      'popular' => $this->getPopularProjects($flavor, $limit, $offset, $max_version),
      'trending' => $this->getTrendingProjects($flavor, $limit, $offset, $max_version),
      default => [],
    };
  }

  public function getProjectsCount(string $category, string $max_version = '', ?string $flavor = null): int
  {
    return match ($category) {
      'recent', 'random', 'most_viewed', 'most_downloaded', 'trending' => $this->countProjects($flavor, $max_version),
      'example' => $this->getExampleProjectsCount($flavor, $max_version),
      'scratch' => $this->getScratchRemixesProjectsCount($flavor, $max_version),
      default => 0,
    };
  }

  public function deleteProject(Project $project): void
  {
    $project->setVisible(false);
    $this->entity_manager->persist($project);
    $this->entity_manager->flush();

    // A deleted project needs no moderation anymore. Evidence stays queued.
    /** @var ContentModerationActionRepository $actions */
    $actions = $this->entity_manager->getRepository(ContentModerationAction::class);
    if (!in_array($project->getId(), $actions->findEvidenceHeldProjectIds(), true)) {
      /** @var ContentReportRepository $reports */
      $reports = $this->entity_manager->getRepository(ContentReport::class);
      $reports->closePendingReports(ContentType::Project->value, (string) $project->getId());
      $reports->closePendingCommentReportsOfProject((string) $project->getId());
    }
  }

  private function getPopularProjects(?string $flavor, int $limit, int $offset, string $max_version): array
  {
    return $this->project_repository->getProjects($flavor, $max_version, $limit, $offset, 'popularity', 'DESC', $this->getCurrentMinorId());
  }
}
