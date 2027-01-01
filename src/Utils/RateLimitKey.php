<?php

declare(strict_types=1);

namespace App\Utils;

use Symfony\Component\HttpFoundation\IpUtils;

class RateLimitKey
{
  /**
   * A single IPv6 client usually controls a whole /64, so it gets one budget for all of it. IPv4 (also
   * IPv4-mapped) addresses and anything that is not an address are the key as they are.
   */
  public static function forIp(string $ip): string
  {
    return false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? $ip : IpUtils::anonymize($ip, 0, 8);
  }
}
