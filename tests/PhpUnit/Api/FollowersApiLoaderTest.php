<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\Services\Followers\FollowersApiLoader;
use App\Api\Services\Search\SearchResponseManager;
use App\Api\Services\User\UserResponseManager;
use App\DB\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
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
      $search_card = $search_response_manager->getBasicUserDataResponse($owner);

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
