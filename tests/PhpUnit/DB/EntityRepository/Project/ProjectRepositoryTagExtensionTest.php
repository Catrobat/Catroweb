<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\Project;

use App\DB\Entity\Project\Extension;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Tag;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ProjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(ProjectRepository::class)]
final class ProjectRepositoryTagExtensionTest extends KernelTestCase
{
  public function testGetProjectsKeysetFiltersByTagAndExtension(): void
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $connection = $entity_manager->getConnection();
    $connection->beginTransaction();

    try {
      $prefix = 'tag-ext-'.bin2hex(random_bytes(6));
      $user = new User();
      $user->setUsername($prefix);
      $user->setEmail($prefix.'@localhost.org');
      $user->setPassword('hash');
      $user->setEnabled(true);
      $entity_manager->persist($user);

      $tag = (new Tag())
        ->setInternalTitle($prefix.'-game')
        ->setTitleLtmCode('tags.game')
        ->setEnabled(true)
      ;
      $extension = (new Extension())
        ->setInternalTitle($prefix.'-arduino')
        ->setTitleLtmCode('extensions.arduino')
        ->setEnabled(true)
      ;
      $entity_manager->persist($tag);
      $entity_manager->persist($extension);

      $tagged_project = $this->createProject($entity_manager, $user, 'Tagged');
      $tagged_project->addTag($tag);

      $extended_project = $this->createProject($entity_manager, $user, 'Extended');
      $extended_project->addExtension($extension);

      $this->createProject($entity_manager, $user, 'Plain');

      $entity_manager->flush();

      $repository = self::getContainer()->get(ProjectRepository::class);
      $this->assertInstanceOf(ProjectRepository::class, $repository);

      $by_tag = $repository->getProjectsKeyset('pocketcode', '', 10, 'uploaded_at', null, null, null, null, $tag->getInternalTitle());
      $this->assertCount(1, $by_tag);
      $this->assertSame($tagged_project->getId(), $by_tag[0]->getId());

      $by_extension = $repository->getProjectsKeyset('pocketcode', '', 10, 'uploaded_at', null, null, null, null, null, $extension->getInternalTitle());
      $this->assertCount(1, $by_extension);
      $this->assertSame($extended_project->getId(), $by_extension[0]->getId());
    } finally {
      $connection->rollBack();
      $entity_manager->clear();
    }
  }

  private function createProject(EntityManagerInterface $entity_manager, User $owner, string $name): Project
  {
    $project = new Project();
    $project->setUser($owner);
    $project->setName($name);
    $project->setCatrobatVersionName('1.0');
    $project->setLanguageVersion('0.99');
    $project->setUploadIp('127.0.0.1');
    $project->setFilesize(1);
    $project->setVisible(true);
    $project->setUploadLanguage('en');
    $project->setUploadedAt(new \DateTime());
    $entity_manager->persist($project);

    return $project;
  }
}
