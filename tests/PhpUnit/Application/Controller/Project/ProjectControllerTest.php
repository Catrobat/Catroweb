<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Controller\Project;

use App\Application\Controller\Project\ProjectController;
use App\DB\Entity\Project\Project;
use App\DB\EntityRepository\Project\ProjectRemixRepository;
use App\DB\EntityRepository\User\Comment\UserCommentRepository;
use App\Moderation\ContentVisibilityManager;
use App\Project\ProjectManager;
use App\Project\ProjectStatisticsService;
use App\Storage\ScreenshotRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * @internal
 */
#[CoversClass(ProjectController::class)]
final class ProjectControllerTest extends TestCase
{
  #[DataProvider('provideProjects')]
  public function testOnlyPublicProjectsMayBeIndexed(bool $private, bool $auto_hidden, bool $visible, bool $noindex): void
  {
    $project = new Project();
    $project->setId('p1');
    $project->setName('Project');
    $project->setPrivate($private);
    $project->setAutoHidden($auto_hidden);
    $project->setVisible($visible);
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($project);

    $response = $this->renderProject(
      $project_manager,
      $this->createStub(ProjectRemixRepository::class),
      static fn (array $parameters): bool => $noindex === $parameters['noindex'],
    );

    $this->assertSame($noindex ? 'noindex' : null, $response->headers->get('X-Robots-Tag'));
  }

  /** @return iterable<string, array{bool, bool, bool, bool}> */
  public static function provideProjects(): iterable
  {
    yield 'public' => [false, false, true, false];
    yield 'private' => [true, false, true, true];
    yield 'hidden by moderation' => [false, true, true, true];
    yield 'not visible, but featured' => [false, false, false, true];
  }

  public function testARemixCanBeComparedWithTheOriginalsItsViewerMaySee(): void
  {
    $this->assertSame(['yes-1'], $this->offeredOriginals(['no-1', 'yes-1']));
    $this->assertSame([], $this->offeredOriginals(['no-1', 'no-2', 'no-3']));
  }

  public function testOriginalsTheViewerMayNotSeeDoNotUseUpTheLimit(): void
  {
    $this->assertSame(['yes-1'], $this->offeredOriginals(['no-1', 'no-2', 'no-3', 'yes-1']));
    $this->assertSame(
      ['yes-1', 'yes-2', 'yes-3'],
      $this->offeredOriginals(['yes-1', 'no-1', 'yes-2', 'no-2', 'yes-3', 'yes-4']),
    );
  }

  /**
   * @param list<string> $parent_ids the remix's public parents; the viewer may see those whose id starts with "yes"
   *
   * @return array<string|null>
   */
  private function offeredOriginals(array $parent_ids): array
  {
    $remix = $this->project('yes');
    $remix->setRemixRoot(false);
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturnCallback(
      static fn (string $id): ?Project => str_starts_with($id, 'no') ? null : $remix,
    );
    $parents = array_map($this->project(...), $parent_ids);
    $remix_repository = $this->createStub(ProjectRemixRepository::class);
    $remix_repository->method('findPublicParents')->willReturnCallback(
      static fn (string $id, int $limit, int $offset): array => array_slice($parents, $offset, $limit),
    );

    $offered = [];
    $this->renderProject($project_manager, $remix_repository, static function (array $parameters) use (&$offered): bool {
      $offered = array_map(static fn (Project $original): ?string => $original->getId(), $parameters['remix_originals']);

      return true;
    });

    return $offered;
  }

  public function testOriginalsAreNotLookedUpForAProjectThatIsNotARemix(): void
  {
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($this->project('p1'));
    $remix_repository = $this->createMock(ProjectRemixRepository::class);
    $remix_repository->expects($this->never())->method('findPublicParents');

    $this->renderProject(
      $project_manager,
      $remix_repository,
      static fn (array $parameters): bool => [] === $parameters['remix_originals'],
    );
  }

  private function project(string $id): Project
  {
    $project = new Project();
    $project->setId($id);
    $project->setName($id);

    return $project;
  }

  private function renderProject(ProjectManager $project_manager, ProjectRemixRepository $remix_repository, \Closure $expects_parameters): Response
  {
    $twig = $this->createMock(Environment::class);
    $twig->expects($this->once())->method('render')
      ->with('Project/ProjectPage.html.twig', $this->callback($expects_parameters))
      ->willReturn('')
    ;
    $container = new Container();
    $container->set('twig', $twig);
    $container->set('security.token_storage', new TokenStorage());

    $controller = new ProjectController(
      $project_manager,
      $this->createStub(ScreenshotRepository::class),
      $this->createStub(TranslatorInterface::class),
      $this->createStub(UserCommentRepository::class),
      $this->createStub(ContentVisibilityManager::class),
      $this->createStub(ProjectStatisticsService::class),
      $remix_repository,
    );
    $controller->setContainer($container);
    $request = Request::create('/app/project/p1');
    $request->setSession(new Session(new MockArraySessionStorage()));

    return $controller->project($request, 'p1');
  }
}
