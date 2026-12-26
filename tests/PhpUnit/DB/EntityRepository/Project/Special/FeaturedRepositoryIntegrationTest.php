<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\Project\Special;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Special\FeaturedProject;
use App\DB\EntityRepository\Project\Special\FeaturedRepository;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(FeaturedRepository::class)]
final class FeaturedRepositoryIntegrationTest extends KernelTestCase
{
  /** Deleting a featured project leaves its entry behind without a project (#8456). */
  public function testEntryWithoutProjectIsListedOnlyWithAUrl(): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);
    $repository = self::getContainer()->get(FeaturedRepository::class);
    $this->assertInstanceOf(FeaturedRepository::class, $repository);

    $owner = $users->insertUser(['name' => 'featured'.bin2hex(random_bytes(6))]);
    $project = $projects->insertProject(['name' => 'featured', 'owned by' => $owner->getUsername()]);

    $with_project = $this->entry($project);
    $with_url = $this->entry(null, 'https://example.org/featured');
    $without_url = $this->entry(null);
    $with_empty_url = $this->entry(null, '');
    foreach ([$with_project, $with_url, $without_url, $with_empty_url] as $entry) {
      $em->persist($entry);
    }
    $em->flush();

    $listed = array_map(static fn (FeaturedProject $entry): ?int => $entry->getId(), $repository->getFeaturedProgramsKeyset(null, 1000));
    $listed_by_offset = array_map(static fn (FeaturedProject $entry): ?int => $entry->getId(), $repository->getFeaturedPrograms(null, 1000));

    foreach ([$listed, $listed_by_offset] as $ids) {
      $this->assertContains($with_project->getId(), $ids);
      $this->assertContains($with_url->getId(), $ids);
      $this->assertNotContains($without_url->getId(), $ids);
      $this->assertNotContains($with_empty_url->getId(), $ids);
    }
  }

  private function entry(?Project $project, ?string $url = null): FeaturedProject
  {
    return new FeaturedProject()->setProject($project)->setImageType('jpg')->setActive(true)->setUrl($url);
  }
}
