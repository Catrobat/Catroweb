<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\Maintenance;

use App\Storage\ScreenshotRepository;
use App\System\Commands\Maintenance\SyncHiddenProjectImagesCommand;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[CoversClass(SyncHiddenProjectImagesCommand::class)]
final class SyncHiddenProjectImagesCommandTest extends KernelTestCase
{
  private ScreenshotRepository $screenshot_repository;

  private EntityManagerInterface $entity_manager;

  private string $hidden_dir;

  /** @var list<string> */
  private array $created_paths = [];

  #[\Override]
  protected function setUp(): void
  {
    $this->screenshot_repository = $this->service(ScreenshotRepository::class);
    $this->entity_manager = $this->service(EntityManagerInterface::class);
    $hidden_dir = self::getContainer()->getParameter('catrobat.hidden_images.dir');
    $this->assertIsString($hidden_dir);
    $this->hidden_dir = $hidden_dir;
  }

  #[\Override]
  protected function tearDown(): void
  {
    new Filesystem()->remove($this->created_paths);
    parent::tearDown();
  }

  public function testMovesWhatRawSqlHidOrRestored(): void
  {
    $visible = $this->insertProjectWithScreenshot();
    $deleted = $this->insertProjectWithScreenshot();
    $moderated = $this->insertProjectWithScreenshot();
    $restored = $this->insertProjectWithScreenshot();
    $this->entity_manager->getConnection()->update('program', ['visible' => 0], ['id' => $deleted]);
    $this->entity_manager->getConnection()->update('program', ['auto_hidden' => 1], ['id' => $moderated]);
    $this->screenshot_repository->sync($restored, static fn (): bool => true);

    $this->runSync()->assertCommandIsSuccessful();

    $this->assertSame(
      [$visible => false, $deleted => true, $moderated => true, $restored => false],
      [
        $visible => $this->isOffTheWeb($visible),
        $deleted => $this->isOffTheWeb($deleted),
        $moderated => $this->isOffTheWeb($moderated),
        $restored => $this->isOffTheWeb($restored),
      ],
    );

    $this->assertStringContainsString('taken off the web: 0, of visible projects put back: 0, failed: 0', $this->runSync()->getDisplay(), 'a second run has nothing to do');
  }

  public function testGoesOnAfterAFailureAndReportsIt(): void
  {
    $ids = [$this->insertProjectWithScreenshot(), $this->insertProjectWithScreenshot()];
    sort($ids);
    foreach ($ids as $id) {
      $this->entity_manager->getConnection()->update('program', ['auto_hidden' => 1], ['id' => $id]);
    }
    new Filesystem()->dumpFile($this->hidden_dir.$ids[0], ''); // a file where the project's folder should go

    $tester = $this->runSync();

    $tester->assertCommandIsSuccessful('cron repeats a failed run every five minutes');
    $this->assertStringContainsString('failed: 1', $tester->getDisplay());
    $this->assertTrue($this->isOffTheWeb($ids[1]));
  }

  private function runSync(): CommandTester
  {
    $tester = new CommandTester($this->service(SyncHiddenProjectImagesCommand::class));
    $tester->execute([]);

    return $tester;
  }

  private function isOffTheWeb(string $project_id): bool
  {
    $path = $this->screenshot_repository->getScreenshotDir($project_id).'screen_'.$project_id.'.png';
    $this->assertFileExists($path);

    return $path !== $this->publicScreenshot($project_id);
  }

  private function insertProjectWithScreenshot(): string
  {
    $user = $this->service(UserDataFixtures::class)->insertUser(['name' => uniqid('images-')]);
    $id = (string) $this->service(ProjectDataFixtures::class)->insertProject(['name' => 'images', 'owned by' => $user->getUsername()])->getId();
    new Filesystem()->dumpFile($this->publicScreenshot($id), 'png');
    $extract_dir = self::getContainer()->getParameter('catrobat.file.extract.dir');
    $this->assertIsString($extract_dir);
    array_push($this->created_paths, $this->publicScreenshot($id), $this->hidden_dir.$id, $extract_dir.$id);

    return $id;
  }

  private function publicScreenshot(string $project_id): string
  {
    return $this->screenshot_repository->getScreenshotDir().'screen_'.$project_id.'.png';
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
}
