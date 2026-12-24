<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Search;

use App\Api\Services\Followers\FollowersApiLoader;
use App\Api\Services\Search\SearchResponseManager;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use OpenAPI\Server\Model\BasicUserDataResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The counts of a user search page come from one query each, and match the ones of a single user.
 *
 * @internal
 */
#[CoversClass(SearchResponseManager::class)]
#[CoversClass(FollowersApiLoader::class)]
final class SearchResponseManagerTest extends KernelTestCase
{
  public function testTheCountsOfAPageMatchTheCountsOfEachUser(): void
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $entity_manager->beginTransaction();

    try {
      $first = $this->createUser($entity_manager);
      $second = $this->createUser($entity_manager);
      $third = $this->createUser($entity_manager);
      $viewer = $this->createUser($entity_manager);
      $first->addFollowing($second);
      $first->addFollowing($third);
      $second->addFollowing($first);
      $viewer->addFollowing($first);
      $this->createProject($entity_manager, $first);
      $this->createProject($entity_manager, $first);
      $this->createProject($entity_manager, $viewer);
      $this->createProject($entity_manager, $viewer)->setPrivate(true);
      $entity_manager->flush();
      $entity_manager->clear();

      $token_storage = self::getContainer()->get(TokenStorageInterface::class);
      $this->assertInstanceOf(TokenStorageInterface::class, $token_storage);
      $viewer = $entity_manager->find(User::class, $viewer->getId());
      $this->assertInstanceOf(User::class, $viewer);
      $token_storage->setToken(new UsernamePasswordToken($viewer, 'api', []));

      $manager = self::getContainer()->get(SearchResponseManager::class);
      $this->assertInstanceOf(SearchResponseManager::class, $manager);
      $users = array_map(static fn (User $user): User => $entity_manager->find(User::class, $user->getId()) ?? $user, [$first, $second, $third, $viewer]);

      /** @var list<BasicUserDataResponse> $page */
      $page = $manager->getUsersSearchResponse($users, 4)['users'];

      $this->assertCount(4, $page);
      foreach ($users as $index => $user) {
        $single = $manager->getBasicUserDataResponse($user);
        $this->assertSame($single->getProjects(), $page[$index]->getProjects(), 'projects of user '.$index);
        $this->assertSame($single->getFollowers(), $page[$index]->getFollowers(), 'followers of user '.$index);
        $this->assertSame($single->getFollowing(), $page[$index]->getFollowing(), 'following of user '.$index);
      }

      // first, second, third, viewer
      $this->assertSame([2, 0, 0, 2], array_map(static fn ($user): ?int => $user->getProjects(), $page), 'the viewer sees their private project');
      $this->assertSame([2, 1, 1, 0], array_map(static fn ($user): ?int => $user->getFollowers(), $page));
      $this->assertSame([2, 1, 0, 1], array_map(static fn ($user): ?int => $user->getFollowing(), $page));
      $loader = self::getContainer()->get(FollowersApiLoader::class);
      $this->assertInstanceOf(FollowersApiLoader::class, $loader);
      $this->assertSame([], $loader->getFollowingCountsForUsers([]));
    } finally {
      $entity_manager->rollback();
      $entity_manager->clear();
    }
  }

  private function createUser(EntityManagerInterface $entity_manager): User
  {
    $name = 'search-'.bin2hex(random_bytes(6));
    $user = new User();
    $user->setUsername($name);
    $user->setEmail($name.'@localhost.org');
    $user->setPassword('hash');
    $user->setEnabled(true);
    $entity_manager->persist($user);

    return $user;
  }

  private function createProject(EntityManagerInterface $entity_manager, User $owner): Project
  {
    $project = new Project();
    $project->setUser($owner);
    $project->setName('Project');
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
