<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security\Authentication;

use App\DB\Entity\User\User;
use App\Security\Authentication\JWTCreatedEventListener;
use App\Security\Authentication\JWTDecodedEventListener;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * @internal
 */
#[CoversClass(JWTCreatedEventListener::class)]
#[CoversClass(JWTDecodedEventListener::class)]
final class AccessTokenOwnerTest extends WebTestCase
{
  private KernelBrowser $client;

  #[\Override]
  protected function setUp(): void
  {
    $this->client = self::createClient();
  }

  public function testAnAccessTokenBelongsToOneAccount(): void
  {
    $first = $this->insertUser();
    $name = $first->getUserIdentifier();
    $jwt_manager = self::getContainer()->get(JWTTokenManagerInterface::class);
    $this->assertInstanceOf(JWTTokenManagerInterface::class, $jwt_manager);
    $token = $jwt_manager->create($first);

    $this->client->request('GET', '/api/users/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    $this->assertResponseStatusCodeSame(200);

    $entity_manager = $this->entityManager();
    $first = $entity_manager->find(User::class, $first->getId());
    $this->assertInstanceOf(User::class, $first);
    $first->setUsername(uniqid('renamed-'));
    $entity_manager->flush();
    $this->insertUser($name);

    $this->client->request('GET', '/api/users/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    $this->assertResponseStatusCodeSame(401);
  }

  private function insertUser(?string $name = null): User
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);

    return $users->insertUser(['name' => $name ?? uniqid('user-'), 'email' => uniqid('mail-').'@example.org']);
  }

  private function entityManager(): EntityManagerInterface
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);

    return $entity_manager;
  }
}
