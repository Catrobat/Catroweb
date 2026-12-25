<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\Entity;

use App\DB\Entity\FeaturedBanner;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\FeaturedStudio;
use App\DB\Entity\Studio\Studio;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Deleting featured content must not be blocked by the row that features it.
 *
 * @internal
 */
#[CoversClass(FeaturedBanner::class)]
#[CoversClass(FeaturedStudio::class)]
final class FeaturedContentForeignKeysTest extends KernelTestCase
{
  public function testFeaturedStudioAndProjectCanBeDeleted(): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);

    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);

    // The shared default user would stay bound to this kernel and break later tests.
    $owner = 'featured-owner-'.uniqid();
    $users->insertUser(['name' => $owner]);
    $project = $projects->insertProject(['name' => 'featured', 'owned by' => $owner]);
    $studio = new Studio()->setName('featured'.uniqid())->setDescription('featured')->setCreatedOn(new \DateTime());
    $featured_studio = new FeaturedStudio()->setStudio($studio);
    $studio_banner = new FeaturedBanner()->setType('studio')->setStudio($studio);
    $project_banner = new FeaturedBanner()->setProject($project);
    foreach ([$studio, $featured_studio, $studio_banner, $project_banner] as $entity) {
      $em->persist($entity);
    }
    $em->flush();

    // Straight in the database, so that only the foreign keys decide.
    $em->getConnection()->delete('studio', ['id' => $studio->getId()]);
    $em->getConnection()->delete('program', ['id' => $project->getId()]);
    $em->clear();

    $this->assertNull($em->find(Studio::class, $studio->getId()));
    $this->assertNull($em->find(Project::class, $project->getId()));
    $this->assertNull($em->find(FeaturedStudio::class, $featured_studio->getId()));
    $kept_studio_banner = $em->find(FeaturedBanner::class, $studio_banner->getId());
    $kept_project_banner = $em->find(FeaturedBanner::class, $project_banner->getId());
    $this->assertInstanceOf(FeaturedBanner::class, $kept_studio_banner);
    $this->assertInstanceOf(FeaturedBanner::class, $kept_project_banner);
    $this->assertNull($kept_studio_banner->getStudio());
    $this->assertNull($kept_project_banner->getProject());

    // Active banners would show up in other tests.
    $em->remove($kept_studio_banner);
    $em->remove($kept_project_banner);
    $em->flush();
  }
}
