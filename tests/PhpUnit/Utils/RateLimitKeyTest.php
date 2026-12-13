<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Utils;

use App\Api\RateLimitTrait;
use App\Utils\RateLimitKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @internal
 */
#[CoversClass(RateLimitKey::class)]
#[CoversTrait(RateLimitTrait::class)]
final class RateLimitKeyTest extends TestCase
{
  #[DataProvider('provideKeys')]
  public function testKeyForIp(string $ip, string $expected): void
  {
    $this->assertSame($expected, RateLimitKey::forIp($ip));
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function provideKeys(): iterable
  {
    yield 'IPv4 is unchanged' => ['203.0.113.7', '203.0.113.7'];
    yield 'IPv6 is cut to its /64' => ['2001:db8:1:2:aaaa:bbbb:cccc:dddd', '2001:db8:1:2::'];
    yield 'IPv6 spelled out in full' => ['2001:0DB8:0001:0002:0000:0000:0000:0001', '2001:db8:1:2::'];
    yield 'IPv4-mapped IPv6 keeps the IPv4 address' => ['::ffff:203.0.113.7', '::ffff:203.0.113.7'];
    yield 'no address' => ['unknown', 'unknown'];
  }

  public function testAddressesOfOneIpv6NetworkShareABucket(): void
  {
    $this->assertTrue($this->isAccepted('2001:db8:1:2::1', $limiter = $this->limiter()));
    $this->assertFalse($this->isAccepted('2001:db8:1:2:ffff:ffff:ffff:ffff', $limiter));
    $this->assertTrue($this->isAccepted('2001:db8:1:3::1', $limiter));
  }

  public function testIpv4AddressesKeepTheirOwnBuckets(): void
  {
    $this->assertTrue($this->isAccepted('203.0.113.7', $limiter = $this->limiter()));
    $this->assertFalse($this->isAccepted('203.0.113.7', $limiter));
    $this->assertTrue($this->isAccepted('203.0.113.8', $limiter));
  }

  private function limiter(): RateLimiterFactory
  {
    return new RateLimiterFactory(['id' => 'test', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new InMemoryStorage());
  }

  private function isAccepted(string $ip, RateLimiterFactory $limiter): bool
  {
    $api = new class {
      use RateLimitTrait;

      public function accepts(string $ip, RateLimiterFactory $limiter): bool
      {
        return null !== $this->checkIpRateLimit($ip, $limiter);
      }
    };

    return $api->accepts($ip, $limiter);
  }
}
