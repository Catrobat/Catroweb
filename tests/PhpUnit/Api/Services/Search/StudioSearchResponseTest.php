<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Search;

use App\Api\Services\Search\SearchResponseManager;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioActivity;
use App\DB\Entity\Studio\StudioProject;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\User;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use OpenAPI\Server\Service\SerializerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(SearchResponseManager::class)]
final class StudioSearchResponseTest extends KernelTestCase
{
  public function testStudioCountsAndQueryBudget(): void
  {
    self::bootKernel(['debug' => true]);
    $container = self::getContainer();
    $entity_manager = $container->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $users = $container->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $manager = $container->get(SearchResponseManager::class);
    $this->assertInstanceOf(SearchResponseManager::class, $manager);
    $profiler = $container->get('doctrine.debug_data_holder');
    $this->assertInstanceOf(DebugDataHolder::class, $profiler);
    $serializer = $container->get(SerializerInterface::class);
    $this->assertInstanceOf(SerializerInterface::class, $serializer);

    $entity_manager->beginTransaction();
    try {
      $owner = $users->insertUser(['is_minor' => 'true']);
      $other = $users->insertUser();
      $now = new \DateTime();
      $populated = new Studio()->setName('Alpha')->setDescription('With projects')->setCreatedOn($now);
      $empty = new Studio()->setName('Zulu')->setDescription('Without members or projects')->setCreatedOn($now);
      $entity_manager->persist($populated);
      $entity_manager->persist($empty);
      foreach ([[$owner, StudioUser::STATUS_ACTIVE], [$other, StudioUser::STATUS_BANNED]] as [$user, $status]) {
        $entity_manager->persist(new StudioUser()->setStudio($populated)->setUser($user)
          ->setStatus($status)->setRole(StudioUser::ROLE_MEMBER)->setCreatedOn($now));
      }
      $this->addProject($entity_manager, $populated, $other);
      $this->addProject($entity_manager, $populated, $other)->setNotForKids(Project::NOT_FOR_KIDS_MODERATOR);
      $this->addProject($entity_manager, $populated, $owner)->setPrivate(true);
      $this->addProject($entity_manager, $populated, $owner)->setHasMissingFiles(true);
      $this->addProject($entity_manager, $populated, $other)->setAutoHidden(true);
      $entity_manager->flush();

      $empty_item = [
        'id' => $empty->getId(), 'name' => 'Zulu', 'description' => 'Without members or projects',
        'members_count' => 0, 'projects_count' => 0,
      ];
      $populated_item = [
        'id' => $populated->getId(), 'name' => 'Alpha', 'description' => 'With projects',
        'members_count' => 1, 'projects_count' => 2,
      ];
      foreach ([
        'empty page' => [[], null, [], 0],
        'single studio' => [[$populated], null, [$populated_item], 2],
        'multiple studios' => [[$empty, $populated], null, [$empty_item, $populated_item], 2],
        'minor owner' => [[$empty, $populated], $owner, [$empty_item, array_replace($populated_item, ['projects_count' => 3])], 2],
        'adult other' => [[$populated], $other, [array_replace($populated_item, ['projects_count' => 3])], 2],
      ] as $case => [$studios, $viewer, $expected, $query_count]) {
        $profiler->reset();
        $response = $manager->getStudiosSearchResponse($studios, 12, $viewer);
        $this->assertSame($query_count, array_sum(array_map('count', $profiler->getData())), $case);
        $this->assertSame(
          ['studios' => $expected, 'studios_total' => 12],
          json_decode($serializer->serialize($response, 'application/json'), true, flags: JSON_THROW_ON_ERROR),
          $case,
        );
      }
    } finally {
      $entity_manager->rollback();
      $entity_manager->clear();
    }
  }

  private function addProject(EntityManagerInterface $entity_manager, Studio $studio, User $owner): Project
  {
    $now = new \DateTime();
    $project = new Project();
    $project->setUser($owner);
    $project->setName('Studio project');
    $project->setCatrobatVersionName('1.0');
    $project->setLanguageVersion('0.99');
    $project->setUploadIp('127.0.0.1');
    $project->setFilesize(1);
    $project->setVisible(true);
    $project->setUploadLanguage('en');
    $project->setUploadedAt($now);
    $activity = new StudioActivity()->setStudio($studio)->setUser($owner)
      ->setType(StudioActivity::TYPE_PROJECT)->setCreatedOn($now)
    ;
    $entity_manager->persist(new StudioProject()->setStudio($studio)->setUser($owner)
      ->setProject($project)->setActivity($activity)->setCreatedOn($now));

    return $project;
  }
}
