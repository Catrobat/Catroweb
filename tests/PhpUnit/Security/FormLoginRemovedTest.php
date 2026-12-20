<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The web login page posts to /api/authentication (throttled, see LoginThrottlingTest). A second password entry point on the main
 * firewall would bypass that throttling, so /login_check must stay gone.
 *
 * @internal
 */
#[CoversNothing]
final class FormLoginRemovedTest extends WebTestCase
{
  #[Group('functional')]
  public function testPostingCredentialsToLoginCheckDoesNotAuthenticate(): void
  {
    $client = self::createClient();
    $client->request('POST', '/login_check', ['_username' => 'admin', '_password' => 'admin', '_csrf_token' => 'anything']);

    $response = $client->getResponse();
    $this->assertSame(404, $response->getStatusCode());
    $this->assertCount(0, $response->headers->getCookies());
  }

  /**
   * The router answers 404 for /login_check before the firewall runs, so the request test above would also pass with form_login back.
   */
  #[Group('functional')]
  public function testMainFirewallHasNoFormLoginAuthenticator(): void
  {
    self::bootKernel();

    $this->assertFalse(self::getContainer()->has('security.authenticator.form_login.main'));
  }
}
