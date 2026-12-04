<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\EntityListener;

use App\DB\Entity\Project\Special\ExampleProject;
use App\DB\Entity\Project\Special\FeaturedProject;
use App\Project\EntityListener\ExampleProjectImageEntityListeners;
use App\Project\EntityListener\FeaturedProjectImageEntityListeners;
use App\Storage\ImageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\File;

/**
 * @internal
 */
#[CoversClass(ExampleProjectImageEntityListeners::class)]
#[CoversClass(FeaturedProjectImageEntityListeners::class)]
#[Group('unit')]
final class SpecialProjectImageEntityListenersTest extends TestCase
{
  public function testExampleProjectListenerGuardsNullFieldsAndUnknownExtension(): void
  {
    $repository = $this->createMock(ImageRepository::class);
    $repository->expects($this->never())->method('save');
    $repository->expects($this->never())->method('remove');

    $em = $this->createStub(EntityManagerInterface::class);
    $listener = new ExampleProjectImageEntityListeners($repository);

    $example = new ExampleProject();
    $example->setImageType('png');
    $file = $this->createStub(File::class);
    $file->method('guessExtension')->willReturn(null);
    $example->file = $file;

    $listener->prePersist($example, new PrePersistEventArgs($example, $em));
    $this->assertSame('', $example->getImageType());

    $listener->postPersist($example, new PostPersistEventArgs($example, $em));
    $listener->postUpdate($example, new PostUpdateEventArgs($example, $em));

    $example->file = null;
    $example->setImageType('webp');
    $changeSet = [];
    $listener->preUpdate($example, new PreUpdateEventArgs($example, $em, $changeSet));
    $this->assertSame('webp', $example->getImageType());

    $listener->preRemove($example, new PreRemoveEventArgs($example, $em));
    $listener->postRemove($example, new PostRemoveEventArgs($example, $em));
  }

  public function testFeaturedProjectListenerGuardsNullFieldsAndUnknownExtension(): void
  {
    $repository = $this->createMock(ImageRepository::class);
    $repository->expects($this->never())->method('save');
    $repository->expects($this->never())->method('remove');

    $em = $this->createStub(EntityManagerInterface::class);
    $listener = new FeaturedProjectImageEntityListeners($repository);

    $featured = new FeaturedProject();
    $featured->setImageType('png');
    $file = $this->createStub(File::class);
    $file->method('guessExtension')->willReturn(null);
    $featured->file = $file;

    $listener->prePersist($featured, new PrePersistEventArgs($featured, $em));
    $this->assertSame('', $featured->getImageType());

    $listener->postPersist($featured, new PostPersistEventArgs($featured, $em));
    $listener->postUpdate($featured, new PostUpdateEventArgs($featured, $em));

    $featured->file = null;
    $featured->setImageType('jpg');
    $changeSet = [];
    $listener->preUpdate($featured, new PreUpdateEventArgs($featured, $em, $changeSet));
    $this->assertSame('jpg', $featured->getImageType());

    $listener->preRemove($featured, new PreRemoveEventArgs($featured, $em));
    $listener->postRemove($featured, new PostRemoveEventArgs($featured, $em));
  }
}
