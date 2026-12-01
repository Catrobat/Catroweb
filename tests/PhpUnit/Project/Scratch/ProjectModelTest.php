<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\Scratch;

use App\Project\Scratch\Converter\ProjectModel;
use App\Project\Scratch\Converter\ScratchConversionException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ProjectModel::class)]
#[Group('unit')]
final class ProjectModelTest extends TestCase
{
  public function testLookElementThrowsScratchConversionExceptionForOutOfBoundsIndex(): void
  {
    $model = new ProjectModel(new \DOMDocument());
    $model->setLooks('sprite', [['name' => 'costume1', 'file' => 'c1.png']]);

    $this->expectException(ScratchConversionException::class);
    $this->expectExceptionMessage('Missing look at index -1 for sprite.');
    $model->lookElement('sprite', -1);
  }

  public function testSoundElementThrowsScratchConversionExceptionForOutOfBoundsIndex(): void
  {
    $model = new ProjectModel(new \DOMDocument());
    $model->setSounds('sprite', [['name' => 'meow', 'file' => 'meow.wav']]);

    $this->expectException(ScratchConversionException::class);
    $this->expectExceptionMessage('Missing sound at index 5 for sprite.');
    $model->soundElement('sprite', 5);
  }
}
