<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\Entity;

use App\DB\Entity\Project\Extension;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\ProjectLike;
use App\DB\Entity\Project\Tag;
use App\DB\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(Project::class)]
#[CoversClass(User::class)]
final class ExtraLazyCollectionsTest extends KernelTestCase
{
  public function testTagsExtensionsAndLikesCountWithoutInitializing(): void
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $connection = $entity_manager->getConnection();
    $connection->beginTransaction();

    try {
      $prefix = 'extra-lazy-'.bin2hex(random_bytes(6));
      $user = new User();
      $user->setUsername($prefix);
      $user->setEmail($prefix.'@localhost.org');
      $user->setPassword('hash');
      $user->setEnabled(true);
      $entity_manager->persist($user);

      $tag = (new Tag())
        ->setInternalTitle($prefix.'-tag')
        ->setTitleLtmCode('tags.game')
        ->setEnabled(true)
      ;
      $extension = (new Extension())
        ->setInternalTitle($prefix.'-ext')
        ->setTitleLtmCode('extensions.arduino')
        ->setEnabled(true)
      ;
      $entity_manager->persist($tag);
      $entity_manager->persist($extension);

      $project = new Project();
      $project->setUser($user);
      $project->setName('Extra Lazy');
      $project->setCatrobatVersionName('1.0');
      $project->setLanguageVersion('0.99');
      $project->setUploadIp('127.0.0.1');
      $project->setFilesize(1);
      $project->setVisible(true);
      $project->setUploadLanguage('en');
      $project->setUploadedAt(new \DateTime());
      $project->addTag($tag);
      $project->addExtension($extension);
      $entity_manager->persist($project);

      $like = new ProjectLike($project, $user, ProjectLike::TYPE_THUMBS_UP);
      $entity_manager->persist($like);

      $entity_manager->flush();

      $project_id = $project->getId();
      $user_id = $user->getId();
      $this->assertIsString($project_id);
      $this->assertIsString($user_id);

      $entity_manager->clear();

      $reloaded_project = $entity_manager->find(Project::class, $project_id);
      $reloaded_user = $entity_manager->find(User::class, $user_id);
      $this->assertInstanceOf(Project::class, $reloaded_project);
      $this->assertInstanceOf(User::class, $reloaded_user);

      foreach ([$reloaded_project->getTags(), $reloaded_project->getExtensions(), $reloaded_user->getLikes()] as $collection) {
        $this->assertInstanceOf(PersistentCollection::class, $collection);
        $this->assertFalse($collection->isInitialized());
        $this->assertCount(1, $collection);
        $this->assertFalse($collection->isInitialized());
      }
    } finally {
      $connection->rollBack();
      $entity_manager->clear();
    }
  }
}
