<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class DefaultSecretsCheck
{
  public function __construct(
    #[Autowire('%env(APP_SECRET)%')]
    private string $app_secret,
    #[Autowire('%env(JWT_PASSPHRASE)%')]
    private string $jwt_passphrase,
    #[Autowire('%env(CAPTCHA_SECRET)%')]
    private string $captcha_secret,
  ) {
  }

  /** @return list<string> Names only, safe to log. */
  public function insecureNames(): array
  {
    $names = [];
    if (hash_equals('93055246cfa39f62f5be97928084989a', $this->app_secret)) {
      $names[] = 'APP_SECRET';
    }
    if (hash_equals('catroweb', $this->jwt_passphrase)) {
      $names[] = 'JWT_PASSPHRASE';
    }
    if (hash_equals('default-secret', $this->captcha_secret)) {
      $names[] = 'CAPTCHA_SECRET';
    }

    return $names;
  }
}
