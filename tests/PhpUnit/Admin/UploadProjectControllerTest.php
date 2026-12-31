<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Admin;

use App\Admin\Projects\UploadProject\UploadProjectController;
use App\DB\Entity\Flavor;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\Project\AddProjectRequest;
use App\Project\ProjectManager;
use App\User\UserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sonata\AdminBundle\Admin\AdminInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * @internal
 */
#[CoversClass(UploadProjectController::class)]
#[Group('unit')]
final class UploadProjectControllerTest extends TestCase
{
  private string $tempFile = '';

  #[\Override]
  protected function tearDown(): void
  {
    if ('' !== $this->tempFile && file_exists($this->tempFile)) {
      unlink($this->tempFile);
    }
  }

  public function testUploadActionKeepsExistingPrivateProjectPrivateWhenCheckboxOmitted(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getUsername')->willReturn('alice');

    $userManager = $this->createStub(UserManager::class);
    $userManager->method('findUserByUsername')->willReturn($user);

    $existingPrivateProject = new Project();
    $existingPrivateProject->setName('Secret Game');
    $existingPrivateProject->setPrivate(true);

    /** @var list<AddProjectRequest> $captured */
    $captured = [];
    $projectManager = $this->createMock(ProjectManager::class);
    $projectManager->expects($this->once())
      ->method('addProject')
      ->willReturnCallback(static function (AddProjectRequest $addRequest) use (&$captured, $existingPrivateProject): Project {
        $captured[] = $addRequest;

        return $existingPrivateProject;
      })
    ;
    $projectManager->expects($this->once())
      ->method('save')
      ->with($existingPrivateProject)
    ;

    $session = new Session(new MockArraySessionStorage());
    $request = $this->createUploadRequest(['username' => 'alice', '_sonata_csrf_token' => 'token'], $session);
    $controller = $this->createController($projectManager, $userManager, $request);

    $response = $controller->uploadAction($request);

    $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
    $this->assertCount(1, $captured);
    $this->assertFalse($captured[0]->isPrivate());
    $this->assertTrue($existingPrivateProject->getPrivate());
    $this->assertCount(1, $session->getFlashBag()->get('sonata_flash_success'));
  }

  /**
   * @param array<string, string> $postParams
   */
  #[DataProvider('privateFieldProvider')]
  public function testUploadActionForwardsParsedPrivateFlagInAddProjectRequest(array $postParams, bool $expectedPrivate): void
  {
    $user = $this->createStub(User::class);
    $user->method('getUsername')->willReturn('alice');

    $userManager = $this->createStub(UserManager::class);
    $userManager->method('findUserByUsername')->willReturn($user);

    $project = new Project();
    $project->setName('New Game');
    $project->setPrivate($expectedPrivate);

    /** @var list<AddProjectRequest> $captured */
    $captured = [];
    $projectManager = $this->createMock(ProjectManager::class);
    $projectManager->expects($this->once())
      ->method('addProject')
      ->willReturnCallback(static function (AddProjectRequest $addRequest) use (&$captured, $project): Project {
        $captured[] = $addRequest;

        return $project;
      })
    ;
    $projectManager->expects($this->once())->method('save')->with($project);

    $session = new Session(new MockArraySessionStorage());
    $request = $this->createUploadRequest(
      array_merge(['username' => 'alice', 'flavor' => Flavor::LUNA, '_sonata_csrf_token' => 'token'], $postParams),
      $session
    );
    $controller = $this->createController($projectManager, $userManager, $request);

    $response = $controller->uploadAction($request);

    $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
    $this->assertCount(1, $captured);
    $this->assertSame(Flavor::LUNA, $captured[0]->getFlavor());
    $this->assertSame($expectedPrivate, $captured[0]->isPrivate());
    $this->assertSame($expectedPrivate, $project->getPrivate());
  }

  /**
   * @return iterable<string, array{array<string, string>, bool}>
   */
  public static function privateFieldProvider(): iterable
  {
    yield 'omitted' => [[], false];
    yield 'zero string' => [['private' => '0'], false];
    yield 'false string' => [['private' => 'false'], false];
    yield 'checked checkbox' => [['private' => '1'], true];
  }

  public function testUploadActionDoesNotSaveWhenAddProjectReturnsNull(): void
  {
    $user = $this->createStub(User::class);
    $userManager = $this->createStub(UserManager::class);
    $userManager->method('findUserByUsername')->willReturn($user);

    $projectManager = $this->createMock(ProjectManager::class);
    $projectManager->expects($this->once())->method('addProject')->willReturn(null);
    $projectManager->expects($this->never())->method('save');

    $session = new Session(new MockArraySessionStorage());
    $request = $this->createUploadRequest(['username' => 'alice', '_sonata_csrf_token' => 'token'], $session);
    $controller = $this->createController($projectManager, $userManager, $request);

    $response = $controller->uploadAction($request);

    $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
    $this->assertCount(1, $session->getFlashBag()->get('sonata_flash_error'));
  }

  /**
   * @param array<string, string> $post
   */
  private function createUploadRequest(array $post, Session $session): Request
  {
    $tmp = tempnam(sys_get_temp_dir(), 'cw_up_');
    $this->assertNotFalse($tmp);
    file_put_contents($tmp, 'zip-bytes');
    $this->tempFile = $tmp;

    $file = new UploadedFile($tmp, 'game.catrobat', 'application/octet-stream', null, true);
    $request = new Request([], $post, [], [], ['project_file' => $file], ['REQUEST_METHOD' => 'POST']);
    $request->setSession($session);

    return $request;
  }

  private function createController(ProjectManager $projectManager, UserManager $userManager, Request $request): UploadProjectController
  {
    $controller = new UploadProjectController($projectManager, $userManager, new NullLogger());

    $admin = $this->createStub(AdminInterface::class);
    $admin->method('isGranted')->willReturn(true);
    new \ReflectionProperty($controller, 'admin')->setValue($controller, $admin);

    $csrf = $this->createStub(CsrfTokenManagerInterface::class);
    $csrf->method('isTokenValid')->willReturn(true);

    $router = $this->createStub(RouterInterface::class);
    $router->method('generate')->willReturn('/admin/projects/upload/list');

    $requestStack = new RequestStack();
    $requestStack->push($request);

    $container = new Container();
    $container->set('security.csrf.token_manager', $csrf);
    $container->set('router', $router);
    $container->set('request_stack', $requestStack);
    $controller->setContainer($container);

    return $controller;
  }
}
