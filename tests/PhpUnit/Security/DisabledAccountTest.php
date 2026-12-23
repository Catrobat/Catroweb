<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security;

use App\Api\AuthenticationApi;
use App\Api\Services\Authentication\AuthenticationApiFacade;
use App\Api\Services\Authentication\AuthenticationApiProcessor;
use App\Api\Services\Authentication\AuthenticationRequestValidator;
use App\DB\Entity\User\User;
use App\Security\Authentication\RestoreCredentials\RestoreCredentialService;
use App\Security\SuspendedUserChecker;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use OpenAPI\Server\Model\OAuthLoginRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The "enabled" switch of the user admin: off means no sign-in, and sessions and tokens that already exist stop working.
 *
 * @internal
 */
#[CoversClass(SuspendedUserChecker::class)]
#[CoversClass(AuthenticationApi::class)]
final class DisabledAccountTest extends WebTestCase
{
  private KernelBrowser $client;

  private User $user;

  #[\Override]
  protected function setUp(): void
  {
    $this->client = self::createClient();
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $this->user = $users->insertUser(['name' => uniqid('disabled-'), 'password' => 'Secret123']);
  }

  public function testPasswordLogin(): void
  {
    $this->login();
    $this->assertResponseStatusCodeSame(200);

    $this->setEnabled(false);
    $this->login();
    $this->assertResponseStatusCodeSame(401);
    $this->login(['HTTP_X_AUTH_MODE' => 'cookie']);
    $this->assertResponseStatusCodeSame(401);

    $this->setEnabled(true);
    $this->login();
    $this->assertResponseStatusCodeSame(200);
  }

  public function testIssuedTokens(): void
  {
    $this->login();
    $tokens = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    $this->client->request('GET', '/api/users/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$tokens['token']]);
    $this->assertResponseStatusCodeSame(200);

    $this->setEnabled(false);
    $this->client->request('GET', '/api/users/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$tokens['token']]);
    $this->assertResponseStatusCodeSame(401);
    $this->client->jsonRequest('POST', '/api/authentication/refresh', ['refresh_token' => $tokens['refresh_token']]);
    $this->assertResponseStatusCodeSame(401);
  }

  public function testOpenWebSession(): void
  {
    $this->user->setSuperAdmin(true);
    $this->entityManager()->flush();
    $this->client->loginUser($this->user, 'main');
    $this->client->request('GET', '/admin/projects/upload/list');
    $this->assertResponseStatusCodeSame(200);

    $this->setEnabled(false);
    $this->client->request('GET', '/admin/projects/upload/list');
    $this->assertResponseRedirects('/app/login');
  }

  public function testOAuthTokenLoginOfTheApp(): void
  {
    $validator = $this->createStub(AuthenticationRequestValidator::class);
    $validator->method('verify')->willReturn(['id' => 'x']);
    $processor = $this->createMock(AuthenticationApiProcessor::class);
    $processor->method('connectUserToAccount')->willReturn(new User());
    $processor->expects($this->never())->method('createJWTByUser');
    $processor->expects($this->never())->method('createRefreshTokenByUser');
    $facade = $this->createStub(AuthenticationApiFacade::class);
    $facade->method('getRequestValidator')->willReturn($validator);
    $facade->method('getProcessor')->willReturn($processor);
    $limiter = new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage());

    $code = 200;
    $headers = [];
    $api = new AuthenticationApi($facade, $limiter, new RequestStack(), $this->createStub(RestoreCredentialService::class), $limiter);
    $this->assertNull($api->authenticationOauthPost(new OAuthLoginRequest(['id_token' => 't', 'resource_owner' => 'google']), $code, $headers));
    $this->assertSame(401, $code);
  }

  /**
   * @param array<string, string> $server
   */
  private function login(array $server = []): void
  {
    $this->client->jsonRequest('POST', '/api/authentication', ['username' => $this->user->getUsername(), 'password' => 'Secret123'], $server);
  }

  private function setEnabled(bool $enabled): void
  {
    $this->entityManager()->createQuery('UPDATE '.User::class.' u SET u.enabled = :enabled WHERE u.id = :id')
      ->setParameter('enabled', $enabled)
      ->setParameter('id', $this->user->getId())
      ->execute()
    ;
  }

  private function entityManager(): EntityManagerInterface
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);

    return $entity_manager;
  }
}
