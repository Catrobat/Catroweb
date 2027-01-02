<?php

declare(strict_types=1);

namespace App\Application\Controller\Project;

use App\Api\Services\Projects\ProjectsRequestValidator;
use App\Application\Controller\Security\LoginRedirectTrait;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ExtensionRepository;
use App\DB\EntityRepository\Project\ProjectRemixRepository;
use App\DB\EntityRepository\Project\TagRepository;
use App\DB\EntityRepository\User\Comment\UserCommentRepository;
use App\DB\Enum\ContentType;
use App\Moderation\ContentVisibilityManager;
use App\Project\ProjectManager;
use App\Project\ProjectStatisticsService;
use App\Project\Upload\ResumableUploadStore;
use App\Storage\ScreenshotRepository;
use Doctrine\ORM\NonUniqueResultException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

class ProjectController extends AbstractController
{
  use LoginRedirectTrait;

  /** A remix has one original, one merged from several projects has more. */
  private const int MAX_REMIX_ORIGINALS = 3;

  public function __construct(
    private readonly ProjectManager $project_manager,
    private readonly ScreenshotRepository $screenshot_repository,
    private readonly TranslatorInterface $translator,
    private readonly UserCommentRepository $comment_repository,
    private readonly ContentVisibilityManager $content_visibility_manager,
    private readonly ProjectStatisticsService $project_statistics_service,
    private readonly ProjectRemixRepository $project_remix_repository,
  ) {
  }

  #[Route(path: '/projects', name: 'projects_browse', methods: ['GET'])]
  public function projectsBrowse(Request $request, TagRepository $tag_repository, ExtensionRepository $extension_repository): Response
  {
    /** @var User|null $user */
    $user = $this->getUser();
    $filter_tag = trim((string) $request->query->get('tag', ''));
    $filter_extension = trim((string) $request->query->get('extension', ''));

    $filter_tag_label = $filter_tag;
    if ('' !== $filter_tag) {
      $tag_entity = $tag_repository->findOneBy(['internal_title' => $filter_tag]);
      if (null !== $tag_entity) {
        $filter_tag_label = $this->translator->trans($tag_entity->getTitleLtmCode(), [], 'catroweb');
      }
    }

    $filter_extension_label = $filter_extension;
    if ('' !== $filter_extension) {
      $extension_entity = $extension_repository->findOneBy(['internal_title' => $filter_extension]);
      if (null !== $extension_entity) {
        $filter_extension_label = $this->translator->trans($extension_entity->getTitleLtmCode(), [], 'catroweb');
      }
    }

    return $this->render('Project/ProjectsBrowse.html.twig', [
      'is_logged_in' => null !== $user,
      'user_id' => null !== $user ? ($user->getId() ?? '') : '',
      'filter_tag' => $filter_tag,
      'filter_tag_label' => $filter_tag_label,
      'filter_extension' => $filter_extension,
      'filter_extension_label' => $filter_extension_label,
    ]);
  }

  #[Route(path: '/project/upload', name: 'project_upload', methods: ['GET'], priority: 10)]
  public function projectUpload(Request $request, ResumableUploadStore $resumable_uploads): Response
  {
    if (!$this->getUser()) {
      return $this->redirectToLogin($request);
    }

    return $this->render('Project/ProjectUpload.html.twig', [
      'max_file_size' => $resumable_uploads->getMaxFileSize(),
    ]);
  }

  #[Route(path: '/program/{id}', name: 'project_deprecated')]
  #[Route(path: '/details/{id}', name: 'catrobat_web_detail', methods: ['GET'])]
  public function legacyProject(Request $request, string $id): RedirectResponse
  {
    return $this->redirectToRoute('project', [
      'id' => $id,
      'theme' => $request->attributes->get('theme'),
    ], Response::HTTP_MOVED_PERMANENTLY);
  }

  #[Route(path: '/project/{id}', name: 'project', defaults: ['id' => 0])]
  public function project(Request $request, string $id): Response
  {
    // {id} is a project id or its custom slug; slugs are never UUID-shaped, so the two can't collide
    $project = $this->project_manager->findProjectIfVisibleToCurrentUser(
      $this->project_manager->findProjectBySlug($id)?->getId() ?? $id
    );
    if (!$project instanceof Project) {
      $this->addFlash('snackbar', $this->translator->trans('snackbar.project_not_found', [], 'catroweb'));

      return $this->redirectToRoute('index');
    }

    $projectId = $project->getId() ?? throw new \RuntimeException('Project ID must not be null');

    $viewed = $request->getSession()->get('viewed', []);
    $this->checkAndAddViewed($request, $project, $viewed);
    $referrer = $request->headers->get('referer');
    $request->getSession()->set('referer', $referrer);
    /** @var User|null $user */
    $user = $this->getUser();
    $logged_in = null !== $user;
    $my_project = $logged_in && $project->getUser() === $user;

    return $this->renderProjectPage('Project/ProjectPage.html.twig', $project, [
      'project_id' => $projectId,
      'project_name' => $project->getName(),
      'project_description' => $project->getDescription(),
      'screenshot_big' => $this->screenshot_repository->getScreenshotWebPath($projectId),
      'my_project' => $my_project,
      'recent_downloads' => $my_project
        ? $this->project_statistics_service->countDownloadsSince($projectId, new \DateTimeImmutable('-30 days'))
        : null,
      'logged_in' => $logged_in,
      'is_whitelisted' => $this->content_visibility_manager->isWhitelisted(ContentType::Project, $projectId),
      'auto_hidden' => $project->getAutoHidden(),
      'max_name_size' => ProjectsRequestValidator::MAX_NAME_LENGTH,
      'max_description_size' => ProjectsRequestValidator::MAX_DESCRIPTION_LENGTH,
      'max_credits_size' => ProjectsRequestValidator::MAX_CREDITS_LENGTH,
      'remix_originals' => $this->getRemixOriginals($project, $projectId),
    ]);
  }

  /**
   * The originals of a remix that its code view offers to compare with.
   *
   * @return list<Project>
   */
  private function getRemixOriginals(Project $project, string $project_id): array
  {
    if ($project->isRemixRoot()) {
      return [];
    }

    // What the viewer may not see (e.g. a minor) does not take the place of an original further down
    $originals = [];
    $offset = 0;
    do {
      $parents = $this->project_remix_repository->findPublicParents($project_id, self::MAX_REMIX_ORIGINALS, $offset);
      foreach ($parents as $parent) {
        if (null !== $this->project_manager->findProjectIfVisibleToCurrentUser($parent->getId())) {
          $originals[] = $parent;
        }
      }
      $offset += self::MAX_REMIX_ORIGINALS;
    } while (count($originals) < self::MAX_REMIX_ORIGINALS && self::MAX_REMIX_ORIGINALS === count($parents));

    return array_slice($originals, 0, self::MAX_REMIX_ORIGINALS);
  }

  /**
   * @throws NonUniqueResultException
   */
  #[Route(path: 'project/comment/{id}', name: 'project_comment', methods: ['GET'])]
  public function projectCommentDetail(Request $request, string $id): Response
  {
    // Comments are only for logged-in users; the login leads back here.
    if (!$this->getUser()) {
      return $this->redirectToLogin($request);
    }

    // A comment on a docs page or in a studio (linked from the moderation queue) is shown there.
    $comment = $this->comment_repository->find($id);
    $doc_path = $comment?->getDocPath();
    if (null !== $doc_path) {
      return $this->redirect($this->generateUrl('docs', ['path' => 'index' === $doc_path ? '' : $doc_path]).'#comments');
    }

    $studio = $comment?->getStudio();
    if (null !== $studio) {
      return $this->redirectToRoute('studio_details', ['id' => $studio->getId()]);
    }

    $arr_comment = $this->comment_repository->getProjectCommentDetailViewData($id);
    if (!isset($arr_comment['program_id'])) {
      return $this->redirectToIndexOnError();
    }

    $project = $this->project_manager->findProjectIfVisibleToCurrentUser($arr_comment['program_id']);
    if (!$project instanceof Project) {
      return $this->redirectToIndexOnError();
    }

    // Comments are hidden from minors.
    $viewer = $this->getUser();
    if ($viewer instanceof User && $viewer->isMinor()) {
      return $this->redirectToRoute('project', ['id' => $project->getId()]);
    }

    $is_hidden = (bool) ($arr_comment['is_reported'] ?? false);
    if ($is_hidden && !$this->isGranted('ROLE_ADMIN')) {
      $current_user = $this->getUser();
      $is_owner = $current_user instanceof User
        && isset($arr_comment['user_id'])
        && $current_user->getId() === (string) $arr_comment['user_id'];

      if (!$is_owner) {
        return $this->redirectToIndexOnError();
      }
    }

    $comment_list = [];

    return $this->renderProjectPage('Project/Comment/Detail.html.twig', $project, [
      'comment' => $arr_comment,
      'replies' => $comment_list,
      'isAdmin' => $this->isGranted('ROLE_ADMIN'),
      'are_replies' => true,
    ]);
  }

  /**
   * Search engines may only index projects that everyone finds on the site: not private ones (reachable by link) nor
   * hidden ones (reachable for their owner and admins, or while featured).
   */
  private function renderProjectPage(string $view, Project $project, array $parameters): Response
  {
    $noindex = $project->getPrivate() || $project->getAutoHidden() || !$project->isVisible();
    $response = $this->render($view, ['project' => $project, 'noindex' => $noindex] + $parameters);
    if ($noindex) {
      $response->headers->set('X-Robots-Tag', 'noindex');
    }

    return $response;
  }

  protected function redirectToIndexOnError(): RedirectResponse
  {
    $this->addFlash('snackbar', $this->translator->trans('snackbar.project_not_found', [], 'catroweb'));

    return $this->redirectToRoute('index');
  }

  private function checkAndAddViewed(Request $request, Project $project, array $viewed): void
  {
    if (!in_array($project->getId(), $viewed, true)) {
      $this->project_statistics_service->increaseViews($project);
      $viewed[] = $project->getId();
      $request->getSession()->set('viewed', $viewed);
    }
  }
}
