<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

/**
 * Boots the app with the TRUSTED_HOSTS value that .env.prod ships.
 *
 * @internal
 */
#[CoversNothing]
final class TrustedHostsTest extends WebTestCase
{
  private mixed $previous_env;

  private mixed $previous_server;

  #[\Override]
  protected function setUp(): void
  {
    parent::setUp();
    $this->previous_env = $_ENV['TRUSTED_HOSTS'] ?? null;
    $this->previous_server = $_SERVER['TRUSTED_HOSTS'] ?? null;

    $prod = new Dotenv()->parse((string) file_get_contents(dirname(__DIR__, 3).'/.env.prod'));
    $_ENV['TRUSTED_HOSTS'] = $_SERVER['TRUSTED_HOSTS'] = $prod['TRUSTED_HOSTS'];
  }

  #[\Override]
  protected function tearDown(): void
  {
    $_ENV['TRUSTED_HOSTS'] = $this->previous_env;
    $_SERVER['TRUSTED_HOSTS'] = $this->previous_server;
    // Static and only set, never cleared, by the next kernel boot.
    Request::setTrustedHosts([]);
    parent::tearDown();
  }

  #[Group('functional')]
  public function testRealHostIsServed(): void
  {
    $client = self::createClient();
    $client->request('GET', 'https://share.catrobat.org/api/health');

    $this->assertSame(200, $client->getResponse()->getStatusCode());
  }

  #[Group('functional')]
  #[DataProvider('provideUnknownHosts')]
  public function testUnknownHostIsRejected(string $host): void
  {
    $client = self::createClient();
    $client->request('GET', '/app/login', server: ['HTTP_HOST' => $host]);

    $this->assertSame(400, $client->getResponse()->getStatusCode());
    $this->assertStringNotContainsString($host, (string) $client->getResponse()->getContent());
  }

  /** @return iterable<string, array{string}> */
  public static function provideUnknownHosts(): iterable
  {
    yield 'foreign host' => ['evil.example'];
    yield 'real host as prefix' => ['share.catrobat.org.evil.example'];
    yield 'real host as suffix' => ['evilshare.catrobat.org'];
    yield 'unescaped dot' => ['shareXcatrobat.org'];
    yield 'lapsed domain' => ['share.catrob.at'];
  }
}
