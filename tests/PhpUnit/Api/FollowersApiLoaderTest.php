<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\Services\Followers\FollowersApiLoader;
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
