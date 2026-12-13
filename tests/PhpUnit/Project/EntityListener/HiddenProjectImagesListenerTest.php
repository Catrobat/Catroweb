<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\EntityListener;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\DB\Enum\ContentType;
use App\Moderation\ContentVisibilityManager;
use App\Project\EntityListener\HiddenProjectImagesListener;
use App\Project\ProjectManager;
use App\Storage\ScreenshotRepository;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[CoversClass(HiddenProjectImagesListener::class)]
final class HiddenProjectImagesListenerTest extends KernelTestCase
{
  /** @var list<string> */
  private array $created_paths = [];

  #[\Override]
  protected function tearDown(): void
  {
    new Filesystem()->remove($this->created_paths);
    parent::tearDown();
  }

  /**
   * @param \Closure(self, Project): void $hide
   * @param \Closure(self, Project): void $restore
   */
  #[DataProvider('provideWaysToHideAProject')]
  public function testImagesLeaveTheWebWithTheProjectAndComeBackWithIt(\Closure $hide, \Closure $restore): void
  {
    $project = $this->insertProjectWithScreenshot();
    $other = $this->insertProjectWithScreenshot();

    $hide($this, $project);
    $this->assertFileDoesNotExist($this->publicScreenshot($project));
    $this->assertFileExists($this->hiddenScreenshot($project));

    $restore($this, $project);
    $this->assertFileExists($this->publicScreenshot($project));
    $this->assertFileDoesNotExist($this->hiddenScreenshot($project));

    $this->assertFileExists($this->publicScreenshot($other));
  }

  /**
   * @return iterable<string, array{\Closure(self, Project): void, \Closure(self, Project): void}>
   */
  public static function provideWaysToHideAProject(): iterable
  {
    yield 'deleted by its owner' => [
      static fn (self $test, Project $project) => $test->service(ProjectManager::class)->deleteProject($project),
      static function (self $test, Project $project): void {
        $project->setVisible(true);
        $test->service(EntityManagerInterface::class)->flush();
      },
    ];

    $moderate = static fn (string $method, ContentType $type): \Closure => static function (self $test, Project $project) use ($method, $type): void {
      $id = ContentType::User === $type ? $project->getUser()?->getId() : $project->getId();
      $test->service(ContentVisibilityManager::class)->{$method}($type, (string) $id);
      $test->service(EntityManagerInterface::class)->flush();
    };

    yield 'hidden by moderation' => [$moderate('hideContent', ContentType::Project), $moderate('showContent', ContentType::Project)];

    yield 'owner banned' => [$moderate('hideContent', ContentType::User), $moderate('showContent', ContentType::User)];
  }

  public function testImagesStayHiddenWhileOneOfTheTwoFlagsIsSet(): void
  {
    $project = $this->insertProjectWithScreenshot();
    $project->setVisible(false);
    $project->setAutoHidden(true);
    $this->service(EntityManagerInterface::class)->flush();

    $project->setAutoHidden(false);
    $this->service(EntityManagerInterface::class)->flush();

    $this->assertFileDoesNotExist($this->publicScreenshot($project));
    $this->assertFileExists($this->hiddenScreenshot($project));
  }

  public function testImagesStayHiddenIfAnotherRequestHidTheProjectMeanwhile(): void
  {
    $project = $this->insertProjectWithScreenshot();
    $project->setAutoHidden(true);
    $this->service(EntityManagerInterface::class)->flush();

    // The entity loaded here doesn't know about this.
    $this->service(EntityManagerInterface::class)->getConnection()->update('program', ['visible' => 0], ['id' => $project->getId()]);
    $project->setAutoHidden(false);
    $this->service(EntityManagerInterface::class)->flush();

    $this->assertFileDoesNotExist($this->publicScreenshot($project));
    $this->assertFileExists($this->hiddenScreenshot($project));
  }

  public function testImagesAreDeletedWithTheAccountOfTheOwner(): void
  {
    $public = $this->insertProjectWithScreenshot();
    $hidden = $this->insertProjectWithScreenshot($public->getUser());
    $other = $this->insertProjectWithScreenshot();
    $hidden->setAutoHidden(true);
    $this->service(EntityManagerInterface::class)->flush();
    $public_image = $this->publicScreenshot($public);
    $hidden_image = $this->hiddenScreenshot($hidden);
    $this->assertFileExists($public_image);
    $this->assertFileExists($hidden_image);

    $owner_id = $public->getUser()?->getId();
    $this->service(EntityManagerInterface::class)->clear(); // the owner was created without projects
    $owner = $this->service(EntityManagerInterface::class)->find(User::class, $owner_id);
    $this->assertInstanceOf(User::class, $owner);
    $this->service(UserManager::class)->delete($owner);

    $this->assertFileDoesNotExist($public_image);
    $this->assertFileDoesNotExist($hidden_image);
    $this->assertFileExists($this->publicScreenshot($other));
  }

  public function testTheThumbnailIsDeletedEvenIfTheScreenshotCannotBe(): void
  {
    $screenshot_repository = $this->createMock(ScreenshotRepository::class);
    $screenshot_repository->method('deleteScreenshot')->willThrowException(new \RuntimeException('no access'));
    $screenshot_repository->expects($this->once())->method('deleteThumbnail')->with('removed');
    $listener = new HiddenProjectImagesListener($screenshot_repository, $this->createStub(ProjectRepository::class), new NullLogger());
    $project = new Project();
    $project->setId('removed');

    $listener->preRemove($project);
    $listener->postFlush();
  }

  public function testAFailedFlushMovesNothing(): void
  {
    $project = $this->insertProjectWithScreenshot();
    $rejected = $this->insertProjectWithScreenshot();

    $project->setAutoHidden(true);
    $rejected->setName(str_repeat('too long', 1000));
    try {
      $this->service(EntityManagerInterface::class)->flush();
      $this->fail('The database accepted the name.');
    } catch (\Doctrine\DBAL\Exception) {
    }
    $this->service(HiddenProjectImagesListener::class)->postFlush(); // of the next entity manager

    $this->assertFileExists($this->publicScreenshot($project));
  }

  public function testAFailedMoveDoesNotBreakTheRequest(): void
  {
    $project = $this->insertProjectWithScreenshot();
    // A file where the project's folder should go.
    new Filesystem()->dumpFile($this->parameter('catrobat.hidden_images.dir').$project->getId(), '');

    $project->setAutoHidden(true);
    $this->service(EntityManagerInterface::class)->flush();

    $this->service(EntityManagerInterface::class)->refresh($project);
    $this->assertTrue($project->getAutoHidden());
    $this->assertFileExists($this->publicScreenshot($project));
  }

  private function insertProjectWithScreenshot(?User $owner = null): Project
  {
    $owner ??= $this->service(UserDataFixtures::class)->insertUser(['name' => uniqid('images-')]);
    $project = $this->service(ProjectDataFixtures::class)->insertProject(['name' => 'images', 'owned by' => $owner->getUsername()]);
    new Filesystem()->dumpFile($this->publicScreenshot($project), 'png');
    array_push(
      $this->created_paths,
      $this->publicScreenshot($project),
      $this->parameter('catrobat.hidden_images.dir').$project->getId(),
      $this->parameter('catrobat.file.extract.dir').$project->getId(),
    );

    return $project;
  }

  private function publicScreenshot(Project $project): string
  {
    return $this->parameter('catrobat.screenshot.dir').'screen_'.$project->getId().'.png';
  }

  private function hiddenScreenshot(Project $project): string
  {
    return $this->parameter('catrobat.hidden_images.dir').$project->getId().'/screenshots/screen_'.$project->getId().'.png';
  }

  /**
   * @template T of object
   *
   * @param class-string<T> $id
   *
   * @return T
   */
  private function service(string $id): object
  {
    $service = self::getContainer()->get($id);
    $this->assertInstanceOf($id, $service);

    return $service;
  }

  private function parameter(string $name): string
  {
    $value = self::getContainer()->getParameter($name);
    $this->assertIsString($value);

    return $value;
  }
}
