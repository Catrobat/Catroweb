<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\Services\Followers\FollowersApiLoader;
use App\Api\Services\Search\SearchResponseManager;
use App\Api\Services\User\UserResponseManager;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\PersistentCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(FollowersApiLoader::class)]
final class FollowersApiLoaderTest extends KernelTestCase
{
  public function testBothRelationshipQueriesBoundHydrationAndBreakUsernameTiesById(): void
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $connection = $entity_manager->getConnection();
    $connection->beginTransaction();

    try {
      $prefix = 'follow-page-'.bin2hex(random_bytes(6));
      $owner = $this->createUser($prefix);
      $entity_manager->persist($owner);
      $related_users = [];

      for ($i = 0; $i < 4; ++$i) {
        $related = $this->createUser($prefix.'-'.$i);
        $related->addFollowing($owner);
        $owner->addFollowing($related);
        $entity_manager->persist($related);
        $related_users[] = $related;
      }

      $entity_manager->flush();

      $ids = [];
      foreach ($related_users as $related) {
        $id = $related->getId();
        $this->assertIsString($id);
        $ids[] = $id;

        // Keep unique canonical names while creating equal displayed usernames.
        $connection->update('fos_user', ['username' => $prefix], ['id' => $id]);
      }

      sort($ids, SORT_STRING);

      $owner_id = $owner->getId();
      $this->assertIsString($owner_id);

      $loader = new FollowersApiLoader($entity_manager);

      foreach ([$loader->getFollowers(...), $loader->getFollowing(...)] as $load) {
        $entity_manager->clear();
        $owner = $entity_manager->find(User::class, $owner_id);
        $this->assertInstanceOf(User::class, $owner);

        $page = $load($owner, 2, null);
        $this->assertSame(array_slice($ids, 0, 2), array_map(static fn (User $user): ?string => $user->getId(), $page['users']));
        $this->assertSame(3, $entity_manager->getUnitOfWork()->size());
        $this->assertSame(4, $page['total_followers']);
        $this->assertSame(4, $page['total_following']);

        $page = $load($owner, 3, ['value' => $prefix, 'id' => $ids[1]]);
        $this->assertSame(array_slice($ids, 2), array_map(static fn (User $user): ?string => $user->getId(), $page['users']));
      }
    } finally {
      $connection->rollBack();
      $entity_manager->clear();
    }
  }

  public function testFollowerAndFollowingCountsExcludeHiddenDisabledAndBlockedConsentAccounts(): void
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $connection = $entity_manager->getConnection();
    $connection->beginTransaction();

    try {
      $prefix = 'follow-count-'.bin2hex(random_bytes(6));
      $owner = $this->createUser($prefix.'-owner');
      $visible = $this->createUser($prefix.'-visible');
      $suspended = $this->createUser($prefix.'-suspended');
      $suspended->setProfileHidden(true);
      $disabled = $this->createUser($prefix.'-disabled');
      $disabled->setEnabled(false);
      $pending = $this->createUser($prefix.'-pending');
      $pending->setConsentStatus('pending');

      foreach ([$owner, $visible, $suspended, $disabled, $pending] as $user) {
        $entity_manager->persist($user);
      }

      foreach ([$visible, $suspended, $disabled, $pending] as $other) {
        $other->addFollowing($owner);
        $owner->addFollowing($other);
      }

      $entity_manager->flush();

      $owner_id = $owner->getId();
      $this->assertIsString($owner_id);

      $loader = self::getContainer()->get(FollowersApiLoader::class);
      $this->assertInstanceOf(FollowersApiLoader::class, $loader);
      $user_response_manager = self::getContainer()->get(UserResponseManager::class);
      $this->assertInstanceOf(UserResponseManager::class, $user_response_manager);

      $counts = $loader->getFollowerCountsForUsers([$owner_id]);
      $this->assertSame([$owner_id => 1], $counts);

      $followers_page = $loader->getFollowers($owner, 10, null);
      $this->assertSame(1, $followers_page['total_followers']);
      $this->assertSame(1, $followers_page['total_following']);

      $card = $user_response_manager->createBasicUserDataResponse($owner, 'ALL');
      $profile = $user_response_manager->createUserProfileResponse($owner, null);
      $search_response_manager = self::getContainer()->get(SearchResponseManager::class);
      $this->assertInstanceOf(SearchResponseManager::class, $search_response_manager);
      $search_response = $search_response_manager->getUsersSearchResponse([$owner], 1);
      $search_card = $search_response['users'][0] ?? null;
      $this->assertNotNull($search_card);

      $this->assertSame(1, $card->getFollowers());
      $this->assertSame(1, $card->getFollowing());
      $this->assertSame(1, $profile->getFollowers());
      $this->assertSame(1, $profile->getFollowing());
      $this->assertSame(1, $search_card->getFollowers());
      $this->assertSame(1, $search_card->getFollowing());
    } finally {
      $connection->rollBack();
      $entity_manager->clear();
    }
  }

  public function testBatchCountsAndExtraLazyFollowing(): void
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $connection = $entity_manager->getConnection();
    $connection->beginTransaction();

    try {
      $prefix = 'batch-count-'.bin2hex(random_bytes(6));
      $alice = $this->createUser($prefix.'-alice');
      $bob = $this->createUser($prefix.'-bob');
      $charlie = $this->createUser($prefix.'-charlie');
      $disabled = $this->createUser($prefix.'-disabled');
      $disabled->setEnabled(false);
      $hidden = $this->createUser($prefix.'-hidden');
      $hidden->setProfileHidden(true);

      $entity_manager->persist($alice);
      $entity_manager->persist($bob);
      $entity_manager->persist($charlie);
      $entity_manager->persist($disabled);
      $entity_manager->persist($hidden);

      $alice->addFollowing($bob);
      $alice->addFollowing($disabled);
      $bob->addFollowing($alice);
      $bob->addFollowing($hidden);
      $charlie->addFollowing($alice);

      $entity_manager->flush();

      $alice_id = $alice->getId();
      $bob_id = $bob->getId();
      $charlie_id = $charlie->getId();
      $this->assertIsString($alice_id);
      $this->assertIsString($bob_id);
      $this->assertIsString($charlie_id);

      $entity_manager->clear();

      $alice_reloaded = $entity_manager->find(User::class, $alice_id);
      $bob_reloaded = $entity_manager->find(User::class, $bob_id);
      $charlie_reloaded = $entity_manager->find(User::class, $charlie_id);
      $this->assertInstanceOf(User::class, $alice_reloaded);
      $this->assertInstanceOf(User::class, $bob_reloaded);
      $this->assertInstanceOf(User::class, $charlie_reloaded);

      $following = $alice_reloaded->getFollowing();
      $this->assertInstanceOf(PersistentCollection::class, $following);
      $this->assertFalse($following->isInitialized());
      $this->assertCount(2, $following);
      $this->assertFalse($following->isInitialized());

      $likes_property = new \ReflectionProperty(Project::class, 'likes');
      $likes_attributes = $likes_property->getAttributes(OneToMany::class);
      $this->assertCount(1, $likes_attributes);
      $this->assertSame('EXTRA_LAZY', $likes_attributes[0]->newInstance()->fetch);

      $loader = self::getContainer()->get(FollowersApiLoader::class);
      $this->assertInstanceOf(FollowersApiLoader::class, $loader);

      $user_ids = [$alice_id, $bob_id, $charlie_id];
      $follower_counts = $loader->getFollowerCountsForUsers($user_ids);
      $this->assertCount(3, $follower_counts);
      $this->assertSame(2, $follower_counts[$alice_id] ?? null);
      $this->assertSame(1, $follower_counts[$bob_id] ?? null);
      $this->assertSame(0, $follower_counts[$charlie_id] ?? null);

      $following_counts = $loader->getFollowingCountsForUsers($user_ids);
      $this->assertCount(3, $following_counts);
      $this->assertSame(1, $following_counts[$alice_id] ?? null);
      $this->assertSame(1, $following_counts[$bob_id] ?? null);
      $this->assertSame(1, $following_counts[$charlie_id] ?? null);
      $this->assertSame([], $loader->getFollowingCountsForUsers([]));

      $search_response_manager = self::getContainer()->get(SearchResponseManager::class);
      $this->assertInstanceOf(SearchResponseManager::class, $search_response_manager);

      $empty_response = $search_response_manager->getUsersSearchResponse([], 0);
      $this->assertSame(['users' => [], 'users_total' => 0], $empty_response);

      $response = $search_response_manager->getUsersSearchResponse([$alice_reloaded, $bob_reloaded, $charlie_reloaded], 3);
      $this->assertSame(3, $response['users_total']);
      $this->assertCount(3, $response['users']);
      $this->assertSame(2, $response['users'][0]->getFollowers());
      $this->assertSame(1, $response['users'][0]->getFollowing());
      $this->assertSame(1, $response['users'][1]->getFollowers());
      $this->assertSame(1, $response['users'][1]->getFollowing());
      $this->assertSame(0, $response['users'][2]->getFollowers());
      $this->assertSame(1, $response['users'][2]->getFollowing());

      $user_response_manager = self::getContainer()->get(UserResponseManager::class);
      $this->assertInstanceOf(UserResponseManager::class, $user_response_manager);
      $empty_list = $user_response_manager->createUsersListResponse([], false, null, 'ALL');
      $this->assertSame([], $empty_list->getData());
      $list = $user_response_manager->createUsersListResponse([$alice_reloaded, $bob_reloaded, $charlie_reloaded], true, 'cursor-1', 'ALL');
      $this->assertTrue($list->isHasMore());
      $this->assertSame('cursor-1', $list->getNextCursor());
      $list_data = $list->getData();
      $this->assertIsArray($list_data);
      $this->assertCount(3, $list_data);
      $this->assertSame(2, $list_data[0]->getFollowers());
      $this->assertSame(1, $list_data[0]->getFollowing());
      $this->assertSame(0, $list_data[2]->getFollowers());
      $this->assertSame(1, $list_data[2]->getFollowing());
    } finally {
      $connection->rollBack();
      $entity_manager->clear();
    }
  }

  private function createUser(string $username): User
  {
    $user = new User();
    $user->setUsername($username);
    $user->setEmail($username.'@localhost.org');
    $user->setPassword('hash');
    $user->setEnabled(true);

    return $user;
  }
}
