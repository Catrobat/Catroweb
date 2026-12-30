<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security;

use App\DB\Entity\User\User;
use App\Security\Authentication\SuspensionAuthenticationFailureEventListener;
use App\Security\SuspendedUserChecker;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * @internal
 */
#[CoversClass(SuspendedUserChecker::class)]
final class PasswordCheckOrderTest extends WebTestCase
{
  private KernelBrowser $client;

  private UserDataFixtures $users;

  #[\Override]
  protected function setUp(): void
  {
    $this->client = self::createClient();
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $this->users = $users;
  }

  /**
   * @param array<string, string> $config
   * @param array<string, string> $server
   */
  #[TestWith([[], []])]
  #[TestWith([['profile_hidden' => 'true'], []])]
  #[TestWith([['enabled' => 'false'], []])]
  #[TestWith([[], ['HTTP_X_AUTH_MODE' => 'cookie']])]
  #[TestWith([['profile_hidden' => 'true'], ['HTTP_X_AUTH_MODE' => 'cookie']])]
  #[TestWith([['enabled' => 'false'], ['HTTP_X_AUTH_MODE' => 'cookie']])]
  public function testPasswordIsCheckedFirst(array $config, array $server): void
  {
    $unknown = $this->login(uniqid('nobody-'), 'Wrong123', $server);
    $this->assertSame(401, $unknown['status']);

    $this->assertSame($unknown, $this->login($this->insertUser($config), 'Wrong123', $server));
  }

  public function testNoticeAfterThePasswordCheck(): void
  {
    $name = $this->insertUser(['profile_hidden' => 'true']);

    $answer = $this->login($name, 'Secret123');
    $this->assertSame(401, $answer['status']);
    $this->assertSame(SuspensionAuthenticationFailureEventListener::RESPONSE_BODY, json_decode($answer['body'], true, 512, \JSON_THROW_ON_ERROR));
    $this->assertSame([], $this->client->getResponse()->headers->getCookies());

    $this->assertSame(200, $this->login($name, 'Secret123', ['HTTP_X_AUTH_MODE' => 'cookie'])['status']);
  }

  public function testRefreshOfASuspendedAccount(): void
  {
    $name = $this->insertUser([]);
    $tokens = json_decode($this->login($name, 'Secret123')['body'], true, 512, \JSON_THROW_ON_ERROR);

    // Straight to the table, so the refresh token is not revoked on the way.
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $entity_manager->createQuery('UPDATE '.User::class.' u SET u.profile_hidden = true WHERE u.username = :name')
      ->setParameter('name', $name)
      ->execute()
    ;

    $this->client->jsonRequest('POST', '/api/authentication/refresh', ['refresh_token' => $tokens['refresh_token']]);
    $this->assertResponseStatusCodeSame(401);
    $this->assertStringNotContainsString('"token"', (string) $this->client->getResponse()->getContent());
  }

  /**
   * @param array<string, string> $config
   */
  private function insertUser(array $config): string
  {
    return (string) $this->users->insertUser(['name' => uniqid('order-'), 'password' => 'Secret123'] + $config)->getUsername();
  }

  /**
   * @param array<string, string> $server
   *
   * @return array{status: int, body: string, headers: list<string>}
   */
  private function login(string $name, string $password, array $server = []): array
  {
    $this->client->jsonRequest('POST', '/api/authentication', ['username' => $name, 'password' => $password], $server);
    $response = $this->client->getResponse();
    $headers = array_map(strval(...), array_keys($response->headers->all()));
    sort($headers);

    return ['status' => $response->getStatusCode(), 'body' => (string) $response->getContent(), 'headers' => $headers];
  }
}
