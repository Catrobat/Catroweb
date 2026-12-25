<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\CatrobatFile;

use App\DB\Entity\Flavor;
use App\DB\Entity\Project\Project;
use App\Project\CatrobatFile\ProjectFlavorEventListener;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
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
}
