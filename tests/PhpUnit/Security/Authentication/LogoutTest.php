<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security\Authentication;

use App\Api\Services\AuthenticationManager;
use App\Application\Controller\Security\LogoutController;
use App\DB\Entity\RefreshToken;
use App\DB\Entity\User\User;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * @internal
 */
#[CoversClass(LogoutController::class)]
#[CoversClass(AuthenticationManager::class)]
final class LogoutTest extends WebTestCase
{
  private KernelBrowser $client;

  #[\Override]
  protected function setUp(): void
  {
    $this->client = self::createClient();
  }

  #[\Override]
  protected function tearDown(): void
  {
    unset($_COOKIE['BEARER'], $_COOKIE['REFRESH_TOKEN']);
    parent::tearDown();
  }

  #[DataProvider('provideLogouts')]
  public function testALogoutRevokesTheRefreshTokenAndLeavesNoBearer(string $method, string $path): void
  {
    $user = $this->insertUser();
    $value = uniqid('token-', true);
    $entity_manager = $this->entityManager();
    $entity_manager->persist(RefreshToken::createForUserWithTtl($value, $user, 3600));
    $entity_manager->flush();

    // Only the refresh cookie: the bearer has expired, so this very request renews it.
    $this->client->getCookieJar()->set(new Cookie('REFRESH_TOKEN', $value));
    $this->client->request($method, $path, server: ['HTTP_X_REFRESH' => 'cookie']);

    $this->assertSame(0, $this->entityManager()->getRepository(RefreshToken::class)->count(['username' => $user->getUserIdentifier()]));
    foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
      if ('BEARER' === $cookie->getName()) {
        $this->assertTrue($cookie->isCleared());
      }
    }
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function provideLogouts(): iterable
  {
    yield 'web' => ['GET', '/app/logout'];
    yield 'api' => ['DELETE', '/api/authentication'];
  }

  private function insertUser(): User
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);

    return $users->insertUser(['name' => uniqid('user-'), 'email' => uniqid('mail-').'@example.org']);
  }

  private function entityManager(): EntityManagerInterface
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);

    return $entity_manager;
  }
}
