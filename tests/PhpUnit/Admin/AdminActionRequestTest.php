<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Admin;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\Project\Event\ProjectAfterInsertEvent;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * Admin actions that change something are POST only and need the token of the page they are on.
 *
 * @internal
 */
#[CoversNothing]
final class AdminActionRequestTest extends WebTestCase
{
  /** Sonata's own actions; the ones that write bring their own form token. */
  private const array SONATA_ACTIONS = ['list', 'create', 'edit', 'show', 'delete', 'batch', 'export', 'acl',
    'history', 'history_view_revision', 'history_compare_revisions'];

  /** Custom actions that only read, and the upload, which answers a GET with a redirect to its form. */
  private const array READ_ONLY = ['admin_approve_projects_skip', 'admin_userdata_retrieve', 'admin_mail_preview', 'admin_upload_project_upload'];

  public function testCustomActionsArePostOnly(): void
  {
    self::bootKernel();
    $routes = $this->customActions();
    $this->assertGreaterThan(20, \count($routes));

    foreach ($routes as $name => $route) {
      if (!\in_array($name, self::READ_ONLY, true)) {
        $this->assertSame(['POST'], $route->getMethods(), $name);
      }
    }
  }

  public function testCustomActionsNeedAToken(): void
  {
    $client = $this->clientOfAnAdmin();
    $paths = ['/admin/projects/upload/upload'];
    foreach ($this->customActions() as $name => $route) {
      if (!\in_array($name, self::READ_ONLY, true)) {
        $paths[] = str_replace('{id}', 'unknown', $route->getPath());
      }
    }

    foreach ($paths as $path) {
      $client->request('POST', $path);
      $this->assertResponseStatusCodeSame(400, $path);
    }

    $client->jsonRequest('POST', '/admin/broadcast-notification/send', ['message' => 'Hello']);
    $this->assertResponseStatusCodeSame(403);
  }

  public function testTheTokenOfThePageIsAccepted(): void
  {
    $client = $this->clientOfAnAdmin();
    $token = $client->request('GET', '/admin/projects/upload/list')->filter('input[name="_sonata_csrf_token"]')->attr('value');

    $client->request('POST', '/admin/system/background-tasks/reset_cron_job?id=unknown', ['_sonata_csrf_token' => $token]);
    $this->assertResponseRedirects('/admin/system/background-tasks/list');

    // Past the token check, stopped by the empty message.
    $client->jsonRequest('POST', '/admin/broadcast-notification/send', ['message' => '', '_token' => $token]);
    $this->assertResponseStatusCodeSame(422);
  }

  /** Flash messages show names as plain text. */
  public function testFlashMessagesShowNamesAsWritten(): void
  {
    $client = $this->clientOfAnAdmin();
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $name = '<b>A</b> & "B" \'C\'';
    $project = new Project();
    $project->setName($name);
    $project->setUser($entity_manager->getRepository(User::class)->findOneBy([], ['createdAt' => 'DESC']));
    $entity_manager->persist($project);
    $entity_manager->flush();
    $id = (string) $project->getId();
    $token = $client->request('GET', '/admin/projects/upload/list')->filter('input[name="_sonata_csrf_token"]')->attr('value');

    $client->followRedirects();
    $messages = [
      '/admin/project/'.$id.'/toggle-protected' => 'Project "'.$name.'" protected.',
      '/admin/project/'.$id.'/toggle-approved' => 'Project "'.$name.'" whitelisted.',
      '/admin/project/'.$id.'/soft-delete' => 'Project "'.$name.'" hidden.',
      '/admin/projects/upload/upload' => 'User "'.$name.'" not found.',
    ];
    foreach ($messages as $path => $message) {
      $alert = $client->request('POST', $path, ['_sonata_csrf_token' => $token, 'username' => $name])->filter('.alert');
      $this->assertStringContainsString($message, $alert->text(), $path);
      $this->assertCount(0, $alert->filter('b'), $path);
    }
  }

  /** The listeners of the upload send notifications, so they have to see the private flag. */
  public function testAPrivateUploadIsPrivateForItsListeners(): void
  {
    $client = $this->clientOfAnAdmin();
    $token = $client->request('GET', '/admin/projects/upload/list')->filter('input[name="_sonata_csrf_token"]')->attr('value');
    $client->disableReboot();
    $dispatcher = self::getContainer()->get('event_dispatcher');
    $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
    $private = [];
    $dispatcher->addListener(ProjectAfterInsertEvent::class, static function (ProjectAfterInsertEvent $event) use (&$private): void {
      $private[] = $event->getProjectEntity()->getPrivate();
    });
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $user = $users->insertUser(['name' => uniqid('user-'), 'password' => 'Secret123']);
    $file = sys_get_temp_dir().'/'.uniqid('upload-', true).'.catrobat';
    copy('tests/TestData/DataFixtures/test.catrobat', $file);

    $client->request('POST', '/admin/projects/upload/upload', [
      '_sonata_csrf_token' => $token, 'username' => $user->getUsername(), 'private' => '1',
    ], ['project_file' => new UploadedFile($file, 'test.catrobat', test: true)]);

    $this->assertResponseRedirects('/admin/projects/upload/list');
    $this->assertSame([true], $private);
  }

  /**
   * @return array<string, Route>
   */
  private function customActions(): array
  {
    $router = self::getContainer()->get(RouterInterface::class);
    $this->assertInstanceOf(RouterInterface::class, $router);

    return array_filter(
      $router->getRouteCollection()->all(),
      static fn (Route $route, string $name): bool => null !== $route->getDefault('_sonata_admin')
        && !\in_array(substr($name, \strlen((string) preg_replace('/('.implode('|', self::SONATA_ACTIONS).')$/', '', $name))), self::SONATA_ACTIONS, true),
      \ARRAY_FILTER_USE_BOTH,
    );
  }

  private function clientOfAnAdmin(): KernelBrowser
  {
    $client = self::createClient();
    $users = self::getContainer()->get(UserDataFixtures::class);
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);

    $admin = $users->insertUser(['name' => uniqid('admin-'), 'password' => 'Secret123']);
    $admin->setSuperAdmin(true);
    $entity_manager->flush();

    return $client->loginUser($admin, 'main');
  }
}
