<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Controller\Project;

use App\Application\Controller\Project\ProjectController;
use App\DB\Entity\Project\Project;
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

    $twig = $this->createMock(Environment::class);
    $twig->expects($this->once())->method('render')
      ->with('Project/ProjectPage.html.twig', $this->callback(static fn (array $parameters): bool => $noindex === $parameters['noindex']))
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
    );
    $controller->setContainer($container);
    $request = Request::create('/app/project/p1');
    $request->setSession(new Session(new MockArraySessionStorage()));

    $response = $controller->project($request, 'p1');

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
}
