<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security\RestoreCredentials;

use App\Api\AuthenticationApi;
use App\DB\Entity\RefreshToken;
use App\DB\Entity\User\RestoreCredential;
use App\DB\Entity\User\RestoreCredentialChallenge;
use App\DB\Entity\User\User;
use App\Security\Authentication\PasswordSessionService;
use App\Security\Authentication\RestoreCredentials\RestoreChallenges;
use App\Security\Authentication\RestoreCredentials\RestoreCredentialService;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * End to end: real WebAuthn ceremonies from a software authenticator against the real endpoints and database.
 *
 * @internal
 */
#[CoversClass(RestoreCredentialService::class)]
#[CoversClass(RestoreChallenges::class)]
#[CoversClass(AuthenticationApi::class)]
final class RestoreCredentialsApiTest extends WebTestCase
{
  private KernelBrowser $client;

  private ?string $lastBearer = null;

  #[\Override]
  protected function setUp(): void
  {
    $this->client = self::createClient();
  }

  public function testPasswordAccountRestoresIntoAnIndependentSession(): void
  {
    $user = $this->insertUser();
    $device_a = $this->passwordLogin($user);
    $authenticator = $this->authenticator();

    $credential_id = $this->register($authenticator, $device_a['token']);
    $this->assertSame($authenticator->credentialIdBase64Url(), $credential_id);

    $device_b = $this->restore($authenticator);
    $this->assertNotSame($device_a['refresh_token'], $device_b['refresh_token']);

    // The restored session is the right account, without an interactive login.
    $this->call('GET', '/api/authentication', null, $device_b['token']);
    $this->assertResponseStatusCodeSame(200);
    $this->call('GET', '/api/users/me', null, $device_b['token']);
    $this->assertSame($user->getUsername(), $this->json()['username'] ?? null);

    // Refresh tokens rotate on use: both devices keep refreshing on their own.
    $devices = ['a' => $device_a, 'b' => $device_b];
    foreach (['a', 'b', 'a', 'b'] as $i => $name) {
      $this->call('POST', '/api/authentication/refresh', ['refresh_token' => $devices[$name]['refresh_token']]);
      $this->assertResponseStatusCodeSame(200, 'refresh '.$i);
      $devices[$name] = $this->session();
    }
    [$device_a, $device_b] = [$devices['a'], $devices['b']];

    // Logging out on one device leaves the other signed in.
    $this->client->request('DELETE', '/api/authentication', server: ['HTTP_X_REFRESH' => $device_b['refresh_token'], 'HTTP_AUTHORIZATION' => 'Bearer '.$device_b['token']]);
    $this->assertResponseStatusCodeSame(200);
    $this->call('POST', '/api/authentication/refresh', ['refresh_token' => $device_a['refresh_token']]);
    $this->assertResponseStatusCodeSame(200);
  }

  public function testGoogleAccountRestores(): void
  {
    $user = $this->insertUser(['oauth_user' => 'true']);
    $user->setGoogleId('google-'.uniqid());
    $this->entityManager()->flush();

    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($user));

    $session = $this->restore($authenticator);
    $this->call('GET', '/api/users/me', null, $session['token']);
    $this->assertSame($user->getUsername(), $this->json()['username'] ?? null);
  }

  public function testOneAccountHasAKeyPerDevice(): void
  {
    $user = $this->insertUser();
    $phone = $this->authenticator();
    $tablet = $this->authenticator();
    $this->register($phone, $this->bearer($user));

    $options = $this->registrationOptions($this->bearer($user));
    $this->assertSame([$phone->credentialIdBase64Url()], array_column($options['excludeCredentials'] ?? [], 'id'));
    $this->registerWith($tablet, $options, $this->bearer($user));

    $this->restore($phone);
    $this->restore($tablet);
  }

  public function testRegistrationOptionsAreForADiscoverableEs256Key(): void
  {
    $options = $this->registrationOptions($this->bearer($this->insertUser()));

    $this->assertTrue($this->client->getResponse()->headers->getCacheControlDirective('no-store'));
    $this->assertSame('share.catrobat.org', $options['rp']['id'] ?? null);
    $this->assertSame([['type' => 'public-key', 'alg' => -7]], $options['pubKeyCredParams'] ?? null);
    $this->assertSame('required', $options['authenticatorSelection']['residentKey'] ?? null);
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $options['challenge'] ?? '');
    // Opaque: neither the user id nor the name, but the same every time.
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $options['user']['id'] ?? '');
  }

  public function testSignInOptionsMatchTheTicket(): void
  {
    $options = $this->signInOptions();

    $this->assertSame(['challenge', 'rpId', 'allowCredentials', 'userVerification'], array_keys($options));
    $this->assertSame('share.catrobat.org', $options['rpId']);
    $this->assertSame([], $options['allowCredentials']);
    $this->assertSame('discouraged', $options['userVerification']);
    $this->assertTrue($this->client->getResponse()->headers->getCacheControlDirective('no-store'));
  }

  public function testSignOutRevokesOnlyTheOwnKey(): void
  {
    $user = $this->insertUser();
    $other = $this->insertUser();
    $authenticator = $this->authenticator();
    $foreign = $this->authenticator();
    $this->register($authenticator, $this->bearer($user));
    $this->register($foreign, $this->bearer($other));

    foreach ([$authenticator, $foreign] as $key) {
      $this->call('POST', '/api/restore-credentials/revoke', ['credential_id' => $key->credentialIdBase64Url()], $this->bearer($user));
      $this->assertResponseStatusCodeSame(204);
    }
    $this->call('POST', '/api/restore-credentials/revoke', ['credential_id' => 'unknown'], $this->bearer($user));
    $this->assertResponseStatusCodeSame(204);

    $this->assertRestoreFails($authenticator);
    $this->restore($foreign);
  }

  public function testAccountSwitchMapsEachKeyToItsOwnAccount(): void
  {
    $first = $this->insertUser();
    $second = $this->insertUser();
    $first_key = $this->authenticator();
    $this->register($first_key, $this->bearer($first));

    // Switching accounts: the app revokes the first key, then enrolls a key for the second account.
    $this->call('POST', '/api/restore-credentials/revoke', ['credential_id' => $first_key->credentialIdBase64Url()], $this->bearer($first));
    $second_key = $this->authenticator();
    $this->register($second_key, $this->bearer($second));

    $this->assertRestoreFails($first_key);
    $session = $this->restore($second_key);
    $this->call('GET', '/api/users/me', null, $session['token']);
    $this->assertSame($second->getUsername(), $this->json()['username'] ?? null);
  }

  public function testAKeyIsNeverMovedToAnotherAccount(): void
  {
    $owner = $this->insertUser();
    $other = $this->insertUser();
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($owner));

    // The same credential id, enrolled again by another account, is refused.
    $this->registerWith($authenticator, $this->registrationOptions($this->bearer($other)), $this->bearer($other), 401);
    $this->assertSame($owner->getId(), $this->storedKey($authenticator)?->getUser()->getId());
  }

  public function testAKnownIdWithAnotherPublicKeyIsRefused(): void
  {
    $user = $this->insertUser();
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($user));
    $record = $this->storedKey($authenticator)?->getRecord();

    $impostor = new SoftwareRestoreAuthenticator(SoftwareRestoreAuthenticator::originFor($_SERVER['RESTORE_CREDENTIALS_ANDROID_CERT_SHA256']), $authenticator->credential_id);
    $this->registerWith($impostor, $this->registrationOptions($this->bearer($user)), $this->bearer($user), 401);
    $this->assertSame($record, $this->storedKey($authenticator)?->getRecord());
  }

  public function testARegistrationOutlivedByACredentialsChangeIsRefused(): void
  {
    $user = $this->insertUser();
    $authenticator = $this->authenticator();
    $options = $this->registrationOptions($this->bearer($user));

    // The password changes while the app finishes the registration (its bearer was checked before).
    $this->entityManager()->getConnection()->executeStatement(
      'UPDATE fos_user SET credentials_changed_at = ? WHERE id = ?',
      [new \DateTime('+2 seconds', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $user->getId()],
    );

    $service = self::getContainer()->get(RestoreCredentialService::class);
    $this->assertInstanceOf(RestoreCredentialService::class, $service);
    try {
      $service->register($this->reload($user), (string) json_encode($authenticator->create($options)));
      $this->fail('A stale registration was stored.');
    } catch (UnauthorizedHttpException) {
    }

    $this->assertNull($this->storedKey($authenticator));
  }

  public function testPasswordResetEndsPendingHandoffs(): void
  {
    $user = $this->insertUser();
    $verifier = Base64UrlSafe::encodeUnpadded(random_bytes(32));
    $this->client->getCookieJar()->set(new Cookie('BEARER', $this->bearer($user)));
    $this->call('POST', '/api/restore-credentials/handoff', ['code_challenge' => Base64UrlSafe::encodeUnpadded(hash('sha256', $verifier, true))]);
    $this->assertResponseStatusCodeSame(201);
    $code = $this->json()['handoff_code'] ?? null;
    $this->client->getCookieJar()->clear();

    $sessions = self::getContainer()->get(PasswordSessionService::class);
    $this->assertInstanceOf(PasswordSessionService::class, $sessions);
    $sessions->resetPassword($this->reload($user), 'new-hash');

    $count = $this->countSessions();
    $this->call('POST', '/api/restore-credentials/handoff/exchange', ['handoff_code' => $code, 'code_verifier' => $verifier]);
    $this->assertFailedWithoutSession($count);
  }

  public function testStaleBackupAfterPasswordResetCannotSignIn(): void
  {
    $user = $this->insertUser();
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($user));

    $sessions = self::getContainer()->get(PasswordSessionService::class);
    $this->assertInstanceOf(PasswordSessionService::class, $sessions);
    $sessions->resetPassword($this->reload($user), 'new-hash');

    $this->assertTrue($this->storedKey($authenticator)?->isRevoked());
    $this->assertRestoreFails($authenticator);
  }

  public function testPasswordChangeAndSuspensionRevokeTheKeys(): void
  {
    foreach (['password change', 'suspension'] as $case) {
      $user = $this->insertUser();
      $authenticator = $this->authenticator();
      $this->register($authenticator, $this->bearer($user));

      $user = $this->reload($user);
      if ('password change' === $case) {
        $user->setPassword('another-hash');
      } else {
        $user->setProfileHidden(true);
        $user->markCredentialsChanged();
      }
      $this->entityManager()->flush();

      $this->assertTrue($this->storedKey($authenticator)?->isRevoked(), $case);
      $this->assertRestoreFails($authenticator);
    }
  }

  public function testSuspendedAccountCannotRestoreEvenWithAnActiveKey(): void
  {
    $user = $this->insertUser();
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($user));

    $this->entityManager()->createQuery('UPDATE '.User::class.' u SET u.profile_hidden = true WHERE u.id = :id')->setParameter('id', $user->getId())->execute();

    $this->assertFalse($this->storedKey($authenticator)?->isRevoked());
    $this->assertRestoreFails($authenticator);
  }

  public function testDisabledAccountCannotRestore(): void
  {
    $user = $this->insertUser();
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($user));

    $this->entityManager()->createQuery('UPDATE '.User::class.' u SET u.enabled = false WHERE u.id = :id')->setParameter('id', $user->getId())->execute();

    $this->assertRestoreFails($authenticator);
  }

  public function testDeletingTheAccountDeletesItsKeys(): void
  {
    $user = $this->insertUser();
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($user));

    $em = $this->entityManager();
    $em->remove($this->reload($user));
    $em->flush();

    $this->assertNull($this->storedKey($authenticator));
    $this->assertRestoreFails($authenticator);
  }

  public function testAChallengeWorksOnce(): void
  {
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($this->insertUser()));
    $assertion = $authenticator->get($this->signInOptions());

    $sessions = $this->countSessions();
    $this->call('POST', '/api/restore-credentials/sign-in/verify', $assertion);
    $this->assertResponseStatusCodeSame(200);
    // A double submit or a replay: the challenge is used up, and no second session is issued.
    $this->call('POST', '/api/restore-credentials/sign-in/verify', $assertion);
    $this->assertFailedWithoutSession($sessions + 1);
  }

  public function testOnlyOneOfTwoCompetingExchangesWins(): void
  {
    $em = $this->entityManager();
    $challenge = uniqid('competing-');
    new RestoreChallenges($em)->issue($challenge, RestoreChallenges::SIGN_IN, 60);

    // Two requests (two entity managers on the same database) both read the row before either deletes it.
    $first_em = new EntityManager($em->getConnection(), $em->getConfiguration());
    $second_em = new EntityManager($em->getConnection(), $em->getConfiguration());
    $this->assertNotNull($first_em->find(RestoreCredentialChallenge::class, $challenge));
    $this->assertNotNull($second_em->find(RestoreCredentialChallenge::class, $challenge));

    $this->assertNotNull(new RestoreChallenges($first_em)->consume($challenge, RestoreChallenges::SIGN_IN));
    $this->assertNull(new RestoreChallenges($second_em)->consume($challenge, RestoreChallenges::SIGN_IN));
  }

  public function testAnExpiredChallengeIsRefused(): void
  {
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($this->insertUser()));
    $options = $this->signInOptions();
    $this->entityManager()->createQuery('UPDATE '.RestoreCredentialChallenge::class.' c SET c.expires_at = :past WHERE c.challenge = :challenge')
      ->setParameter('past', new \DateTime('-1 minute', new \DateTimeZone('UTC')), 'utc_datetime')
      ->setParameter('challenge', $options['challenge'])
      ->execute()
    ;

    $sessions = $this->countSessions();
    $this->call('POST', '/api/restore-credentials/sign-in/verify', $authenticator->get($options));
    $this->assertFailedWithoutSession($sessions);
  }

  public function testARegistrationChallengeIsBoundToItsAccount(): void
  {
    $victim = $this->insertUser();
    $attacker = $this->insertUser();
    $options = $this->registrationOptions($this->bearer($victim));

    $this->registerWith($this->authenticator(), $options, $this->bearer($attacker), 401);
    // A sign-in challenge is no registration challenge either.
    $this->registerWith($this->authenticator(), ['challenge' => $this->signInOptions()['challenge']] + $options, $this->bearer($victim), 401);
  }

  public function testAUserHandleOfAnotherAccountIsRefused(): void
  {
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($this->insertUser()));
    $other_account_handle = $this->registrationOptions($this->bearer($this->insertUser()))['user']['id'];

    $authenticator->withUserHandle($other_account_handle);
    $this->assertRestoreFails($authenticator);
  }

  public function testAnotherAppSigningIdentityIsRefused(): void
  {
    $debug_build = SoftwareRestoreAuthenticator::originFor(hash('sha256', 'debug key'));
    $user = $this->insertUser();
    $this->registerWith(new SoftwareRestoreAuthenticator($debug_build), $this->registrationOptions($this->bearer($user)), $this->bearer($user), 401);

    // A key registered by the real app, then used (correctly signed) by an app with another signing certificate.
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($user));
    $authenticator->withOrigin($debug_build);
    $this->assertRestoreFails($authenticator);
  }

  public function testAnInvalidSignatureIsRefused(): void
  {
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($this->insertUser()));
    $assertion = $authenticator->get($this->signInOptions());
    $signature = Base64UrlSafe::decodeNoPadding($assertion['response']['signature']);
    $assertion['response']['signature'] = Base64UrlSafe::encodeUnpadded(substr($signature, 0, -1).\chr(\ord($signature[-1]) ^ 1));

    $sessions = $this->countSessions();
    $this->call('POST', '/api/restore-credentials/sign-in/verify', $assertion);
    $this->assertFailedWithoutSession($sessions);
  }

  public function testUserPresenceIsRequired(): void
  {
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($this->insertUser()));

    $sessions = $this->countSessions();
    $this->call('POST', '/api/restore-credentials/sign-in/verify', $authenticator->get($this->signInOptions(), false));
    $this->assertFailedWithoutSession($sessions);
  }

  public function testUnknownKeyFailsLikeEveryOtherFailure(): void
  {
    $sessions = $this->countSessions();
    $unregistered = $this->authenticator();
    $unregistered->withUserHandle(Base64UrlSafe::encodeUnpadded(random_bytes(32)));
    $this->assertRestoreFails($unregistered);
    $unknown = $this->client->getResponse()->getContent();

    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($this->insertUser()));
    $this->call('POST', '/api/restore-credentials/revoke', ['credential_id' => $authenticator->credentialIdBase64Url()], $this->lastBearer);
    $this->assertRestoreFails($authenticator);

    $this->assertSame($unknown, $this->client->getResponse()->getContent());
    $this->assertSame($sessions, $this->countSessions());
  }

  public function testMalformedBodiesAre400(): void
  {
    $this->call('POST', '/api/restore-credentials/sign-in/verify', ['id' => 'x', 'type' => 'public-key', 'response' => ['clientDataJSON' => 'not json']]);
    $this->assertResponseStatusCodeSame(400);

    // Double-encoded (a JSON string instead of the object) is malformed too.
    $this->client->request('POST', '/api/restore-credentials/sign-in/verify', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode('{"id":"x"}', \JSON_THROW_ON_ERROR));
    $this->assertResponseStatusCodeSame(400);

    $user = $this->insertUser();
    $authenticator = $this->authenticator();
    $this->register($authenticator, $this->bearer($user));
    $this->call('POST', '/api/restore-credentials/registration/verify', $authenticator->get($this->signInOptions()), $this->bearer($user));
    $this->assertResponseStatusCodeSame(400);
  }

  public function testEnrollmentNeedsASession(): void
  {
    $this->call('POST', '/api/restore-credentials/registration/options', []);
    $this->assertResponseStatusCodeSame(401);
    $this->call('POST', '/api/restore-credentials/revoke', ['credential_id' => 'x']);
    $this->assertResponseStatusCodeSame(401);
  }

  public function testWebViewHandoff(): void
  {
    $user = $this->insertUser();
    $verifier = Base64UrlSafe::encodeUnpadded(random_bytes(32));
    $challenge = Base64UrlSafe::encodeUnpadded(hash('sha256', $verifier, true));

    // The app's own bearer token can't hand off; the WebView's cookie session can.
    $this->call('POST', '/api/restore-credentials/handoff', ['code_challenge' => $challenge], $this->bearer($user));
    $this->assertResponseStatusCodeSame(401);

    $this->client->getCookieJar()->set(new Cookie('BEARER', $this->bearer($user)));
    $this->call('POST', '/api/restore-credentials/handoff', ['code_challenge' => $challenge]);
    $this->assertResponseStatusCodeSame(201);
    $code = $this->json()['handoff_code'] ?? null;
    $this->assertIsString($code);
    $this->client->getCookieJar()->clear();

    $sessions = $this->countSessions();
    $this->call('POST', '/api/restore-credentials/handoff/exchange', ['handoff_code' => $code, 'code_verifier' => $verifier."\n"]);
    $this->assertResponseStatusCodeSame(400);
    $this->call('POST', '/api/restore-credentials/handoff/exchange', ['handoff_code' => $code, 'code_verifier' => Base64UrlSafe::encodeUnpadded(random_bytes(32))]);
    // A wrong verifier uses the code up as well.
    $this->assertFailedWithoutSession($sessions);
    $this->call('POST', '/api/restore-credentials/handoff/exchange', ['handoff_code' => $code, 'code_verifier' => $verifier]);
    $this->assertFailedWithoutSession($sessions);

    $this->client->getCookieJar()->set(new Cookie('BEARER', $this->bearer($user)));
    $this->call('POST', '/api/restore-credentials/handoff', ['code_challenge' => $challenge]);
    $code = $this->json()['handoff_code'] ?? null;
    $this->client->getCookieJar()->clear();
    $this->call('POST', '/api/restore-credentials/handoff/exchange', ['handoff_code' => $code, 'code_verifier' => $verifier]);
    $this->assertResponseStatusCodeSame(200);
    $session = $this->json();
    $this->assertIsString($session['refresh_token'] ?? null);
    $this->call('GET', '/api/users/me', null, $session['token']);
    $this->assertSame($user->getUsername(), $this->json()['username'] ?? null);
  }

  public function testAssetLinksListTheAppForTheConfiguredCertificates(): void
  {
    $this->client->request('GET', '/.well-known/assetlinks.json');

    $this->assertResponseStatusCodeSame(200);
    $statements = $this->json();
    $this->assertSame(['delegate_permission/common.handle_all_urls', 'delegate_permission/common.get_login_creds'], $statements[0]['relation'] ?? null);
    $this->assertSame('org.catrobat.catroid', $statements[0]['target']['package_name'] ?? null);
    $this->assertSame([$_SERVER['RESTORE_CREDENTIALS_ANDROID_CERT_SHA256']], $statements[0]['target']['sha256_cert_fingerprints'] ?? null);
  }

  /**
   * @param array<string, mixed> $config
   */
  private function insertUser(array $config = []): User
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);

    return $users->insertUser(['name' => uniqid('restore-'), 'password' => 'Secret123'] + $config);
  }

  private function reload(User $user): User
  {
    $reloaded = $this->entityManager()->find(User::class, $user->getId());
    $this->assertInstanceOf(User::class, $reloaded);

    return $reloaded;
  }

  /**
   * @return array{token: string, refresh_token: string}
   */
  private function passwordLogin(User $user): array
  {
    $this->call('POST', '/api/authentication', ['username' => $user->getUsername(), 'password' => 'Secret123']);
    $this->assertResponseStatusCodeSame(200);

    return $this->session();
  }

  private function bearer(User $user): string
  {
    $jwt = self::getContainer()->get(JWTTokenManagerInterface::class);
    $this->assertInstanceOf(JWTTokenManagerInterface::class, $jwt);

    return $this->lastBearer = $jwt->create($this->reload($user));
  }

  private function authenticator(): SoftwareRestoreAuthenticator
  {
    return new SoftwareRestoreAuthenticator(SoftwareRestoreAuthenticator::originFor($_SERVER['RESTORE_CREDENTIALS_ANDROID_CERT_SHA256']));
  }

  /**
   * @return array<string, mixed>
   */
  private function registrationOptions(string $bearer): array
  {
    $this->call('POST', '/api/restore-credentials/registration/options', [], $bearer);
    $this->assertResponseStatusCodeSame(200);

    return $this->json();
  }

  /**
   * @return array<string, mixed>
   */
  private function signInOptions(): array
  {
    $this->call('POST', '/api/restore-credentials/sign-in/options', []);
    $this->assertResponseStatusCodeSame(200);

    return $this->json();
  }

  private function register(SoftwareRestoreAuthenticator $authenticator, string $bearer): string
  {
    return (string) $this->registerWith($authenticator, $this->registrationOptions($bearer), $bearer);
  }

  /**
   * @param array<string, mixed> $options
   */
  private function registerWith(SoftwareRestoreAuthenticator $authenticator, array $options, string $bearer, int $expected = 201): ?string
  {
    $this->call('POST', '/api/restore-credentials/registration/verify', $authenticator->create($options), $bearer);
    $this->assertResponseStatusCodeSame($expected);

    return 201 === $expected ? ($this->json()['credential_id'] ?? null) : null;
  }

  /**
   * @return array{token: string, refresh_token: string}
   */
  private function restore(SoftwareRestoreAuthenticator $authenticator): array
  {
    $this->call('POST', '/api/restore-credentials/sign-in/verify', $authenticator->get($this->signInOptions()));
    $this->assertResponseStatusCodeSame(200);
    $this->assertTrue($this->client->getResponse()->headers->getCacheControlDirective('no-store'));

    return $this->session();
  }

  private function assertRestoreFails(SoftwareRestoreAuthenticator $authenticator): void
  {
    $options = $this->signInOptions();
    $sessions = $this->countSessions();
    $this->call('POST', '/api/restore-credentials/sign-in/verify', $authenticator->get($options));
    $this->assertFailedWithoutSession($sessions);
  }

  private function assertFailedWithoutSession(int $sessions): void
  {
    $this->assertResponseStatusCodeSame(401);
    $this->assertSame('unauthorized', $this->json()['error']['type'] ?? null);
    $this->assertStringNotContainsString('token', (string) $this->client->getResponse()->getContent());
    $this->assertSame($sessions, $this->countSessions());
  }

  private function storedKey(SoftwareRestoreAuthenticator $authenticator): ?RestoreCredential
  {
    $em = $this->entityManager();
    $em->clear();

    return $em->getRepository(RestoreCredential::class)->findOneBy(['credential_id' => $authenticator->credentialIdBase64Url()]);
  }

  private function countSessions(): int
  {
    return $this->entityManager()->getRepository(RefreshToken::class)->count([]);
  }

  /**
   * @param array<string, mixed>|null $body
   */
  private function call(string $method, string $uri, ?array $body, ?string $bearer = null): void
  {
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if (null !== $bearer) {
      $server['HTTP_AUTHORIZATION'] = 'Bearer '.$bearer;
    }

    $this->client->request($method, $uri, server: $server, content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
  }

  /**
   * @return array<mixed>
   */
  private function json(): array
  {
    $json = json_decode((string) $this->client->getResponse()->getContent(), true);

    return \is_array($json) ? $json : [];
  }

  /**
   * @return array{token: string, refresh_token: string}
   */
  private function session(): array
  {
    $session = $this->json();
    $this->assertIsString($session['token'] ?? null);
    $this->assertIsString($session['refresh_token'] ?? null);

    return ['token' => $session['token'], 'refresh_token' => $session['refresh_token']];
  }

  private function entityManager(): EntityManagerInterface
  {
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);

    return $em;
  }
}
