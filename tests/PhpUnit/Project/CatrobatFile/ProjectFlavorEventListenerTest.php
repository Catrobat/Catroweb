<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\CatrobatFile;

use App\DB\Entity\Flavor;
use App\DB\Entity\Project\Project;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use App\Project\CatrobatFile\ProjectFlavorEventListener;
use App\Project\Event\ProjectBeforePersistEvent;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[CoversClass(ProjectFlavorEventListener::class)]
class ProjectFlavorEventListenerTest extends TestCase
{
  private ProjectFlavorEventListener $program_flavor_listener;

  private RequestStack $stack;

  #[\Override]
  protected function setUp(): void
  {
    $this->stack = new RequestStack();
    $this->program_flavor_listener = new ProjectFlavorEventListener($this->stack);
  }

  public function testSetsTheFlavorOfAProgramBasedOnItsRequestFlavor(): void
  {
    $project = new Project();
    $request = new Request();

    $request->attributes->set('flavor', Flavor::POCKETCODE);
    $this->stack->push($request);
    $this->program_flavor_listener->checkFlavor($project);
    Assert::assertEquals(Flavor::POCKETCODE, $project->getFlavor());

    $request->attributes->set('flavor', Flavor::PHIROCODE);
    $this->stack->push($request);
    $this->program_flavor_listener->checkFlavor($project);
    Assert::assertEquals(Flavor::PHIROCODE, $project->getFlavor());
  }

  public function testKeepsExistingFlavorWithoutRequestAndDefaultsEmptyToPocketcode(): void
  {
    $projectWithFlavor = new Project();
    $projectWithFlavor->setFlavor('luna');

    $this->program_flavor_listener->checkFlavor($projectWithFlavor);
    Assert::assertSame('luna', $projectWithFlavor->getFlavor());

    $projectWithoutFlavor = new Project();
    $this->program_flavor_listener->checkFlavor($projectWithoutFlavor);
    Assert::assertSame(Flavor::POCKETCODE, $projectWithoutFlavor->getFlavor());
  }

  #[DataProvider('uploadFlavors')]
  public function testResolvesUploadFlavor(?string $project_flavor, ?string $request_flavor, bool $preserve_flavor, string $expected): void
  {
    $project = new Project();
    $project->setFlavor($project_flavor);
    if (null !== $request_flavor) {
      $request = new Request();
      $request->attributes->set('flavor', $request_flavor);
      $this->stack->push($request);
    }

    $this->program_flavor_listener->onEvent(new ProjectBeforePersistEvent(
      $this->createStub(ExtractedCatrobatFile::class),
      $project,
      $preserve_flavor,
    ));

    Assert::assertSame($expected, $project->getFlavor());
  }

  public static function uploadFlavors(): iterable
  {
    yield 'session flavor during HTTP completion' => [Flavor::LUNA, Flavor::POCKETCODE, true, Flavor::LUNA];
    yield 'session flavor during worker completion' => [Flavor::LUNA, null, true, Flavor::LUNA];
    yield 'legacy request flavor overrides project flavor' => [Flavor::LUNA, Flavor::PHIROCODE, false, Flavor::PHIROCODE];
    yield 'request flavor when project flavor is unset' => [null, Flavor::PHIROCODE, true, Flavor::PHIROCODE];
    yield 'default with null flavor and no request' => [null, null, false, Flavor::POCKETCODE];
    yield 'default with empty flavor and no request' => ['', null, false, Flavor::POCKETCODE];
  }
}
