<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Authentication;

use App\Api\Services\Authentication\AuthenticationRequestValidator;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tokens are signed with a locally generated RSA key; the provider key sets are served by a Guzzle mock, so no network.
 *
 * @internal
 */
#[CoversClass(AuthenticationRequestValidator::class)]
class AuthenticationRequestValidatorTest extends TestCase
{
  private const string GOOGLE_ID = 'google-client-id';
  private const string APPLE_ID = 'org.catrobat.app';
  private const string KID = 'test-key';

  private static \OpenSSLAsymmetricKey $key;

  #[\Override]
  public static function setUpBeforeClass(): void
  {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
    self::$key = $key;
  }

  public function testUnknownProviderIsRejectedWithoutTouchingTheToken(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    $this->validator()->verify('test', 'ee.ee.ee');
  }

  public function testFacebookIsNoLongerAcceptedAsProvider(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    $this->validator()->verify('facebook', $this->sign(['user_id' => 'fb-1', 'email' => 'fb@example.com', 'name' => 'FB User', 'issued_at' => time() - 60, 'expires_at' => time() + 3600]));
  }

  public function testValidGoogleTokenReturnsItsClaims(): void
  {
    $token = $this->sign(['iss' => 'https://accounts.google.com', 'aud' => self::GOOGLE_ID, 'sub' => 'g-1', 'email' => 'g@example.com', 'name' => 'G User', 'email_verified' => true] + $this->times());

    $this->assertSame(
      ['id' => 'g-1', 'email' => 'g@example.com', 'name' => 'G User', 'email_verified' => true],
      $this->validator()->verify('google', $token),
    );
  }

  public function testExpiredGoogleTokenIsInvalid(): void
  {
    $token = $this->sign(['iss' => 'https://accounts.google.com', 'aud' => self::GOOGLE_ID, 'sub' => 'g-1', 'email' => 'g@example.com'] + $this->times(expired: true));

    $this->assertNull($this->validator()->verify('google', $token));
  }

  public function testGoogleTokenForAnotherClientIsInvalid(): void
  {
    $token = $this->sign(['iss' => 'https://accounts.google.com', 'aud' => 'someone-else', 'sub' => 'g-1', 'email' => 'g@example.com'] + $this->times());

    $this->assertNull($this->validator()->verify('google', $token));
  }

  public function testGoogleTokenFromAnotherIssuerIsInvalid(): void
  {
    $token = $this->sign(['iss' => 'https://evil.example.com', 'aud' => self::GOOGLE_ID, 'sub' => 'g-1', 'email' => 'g@example.com'] + $this->times());

    $this->assertNull($this->validator()->verify('google', $token));
  }

  public function testGoogleTokenWithTheIssuerWithoutSchemeIsValid(): void
  {
    $token = $this->sign(['iss' => 'accounts.google.com', 'aud' => self::GOOGLE_ID, 'sub' => 'g-1', 'email' => 'g@example.com'] + $this->times());

    $this->assertSame(
      ['id' => 'g-1', 'email' => 'g@example.com', 'name' => null, 'email_verified' => false],
      $this->validator()->verify('google', $token),
    );
  }

  public function testGoogleTokenWithoutExpirationIsInvalid(): void
  {
    $token = $this->sign(['iss' => 'https://accounts.google.com', 'aud' => self::GOOGLE_ID, 'sub' => 'g-1', 'email' => 'g@example.com', 'iat' => time() - 60]);

    $this->assertNull($this->validator()->verify('google', $token));
  }

  public function testGoogleTokenWithoutSubjectIsInvalid(): void
  {
    $token = $this->sign(['iss' => 'https://accounts.google.com', 'aud' => self::GOOGLE_ID, 'email' => 'g@example.com'] + $this->times());

    $this->assertNull($this->validator()->verify('google', $token));
  }

  public function testGoogleTokenSignedWithAnUnknownKeyIsInvalid(): void
  {
    $token = $this->sign(['iss' => 'https://accounts.google.com', 'aud' => self::GOOGLE_ID, 'sub' => 'g-1', 'email' => 'g@example.com'] + $this->times(), 'other-key');

    $this->assertNull($this->validator()->verify('google', $token));
  }

  public function testGoogleTokenSignedWithAnotherPrivateKeyIsInvalid(): void
  {
    $attacker = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $attacker);
    // Right key id, claims and algorithm, but not signed by the provider's key
    $token = JWT::encode(['iss' => 'https://accounts.google.com', 'aud' => self::GOOGLE_ID, 'sub' => 'g-1', 'email' => 'g@example.com'] + $this->times(), $attacker, 'RS256', self::KID);

    $this->assertNull($this->validator()->verify('google', $token));
  }

  public function testGoogleTokenWithAnotherAlgorithmIsInvalid(): void
  {
    // Algorithm confusion: an HS256 token "signed" with the public key's modulus must not pass an RS256 key
    $details = openssl_pkey_get_details(self::$key);
    self::assertIsArray($details);
    $token = JWT::encode(['iss' => 'https://accounts.google.com', 'aud' => self::GOOGLE_ID, 'sub' => 'g-1', 'email' => 'g@example.com'] + $this->times(), $details['rsa']['n'], 'HS256', self::KID);

    $this->assertNull($this->validator()->verify('google', $token));
  }

  public function testGoogleTokenWithoutKeyIdIsInvalidWithoutDownloadingTheKeys(): void
  {
    $token = JWT::encode(['iss' => 'https://accounts.google.com', 'aud' => self::GOOGLE_ID, 'sub' => 'g-1'] + $this->times(), self::$key, 'RS256');
    // An empty mock queue throws on any request
    $http = new Client(['handler' => HandlerStack::create(new MockHandler([]))]);

    $this->assertNull((new AuthenticationRequestValidator(self::GOOGLE_ID, self::APPLE_ID, $http))->verify('google', $token));
  }

  public function testValidAppleTokenReturnsItsClaimsAndFetchesTheKeysOnce(): void
  {
    $token = $this->sign(['iss' => 'https://appleid.apple.com', 'aud' => self::APPLE_ID, 'sub' => '001234.abcd', 'email' => 'a@example.com', 'email_verified' => 'true'] + $this->times());

    // The mock holds one response only: a second key download would throw.
    $this->assertSame(
      ['id' => '001234.abcd', 'email' => 'a@example.com', 'email_verified' => 'true'],
      $this->validator()->verify('apple', $token),
    );
  }

  public function testExpiredAppleTokenIsInvalid(): void
  {
    $token = $this->sign(['iss' => 'https://appleid.apple.com', 'aud' => self::APPLE_ID, 'sub' => '001234.abcd', 'email' => 'a@example.com'] + $this->times(expired: true));

    $this->assertNull($this->validator()->verify('apple', $token));
  }

  public function testAppleTokenForAnotherAppIsInvalid(): void
  {
    $token = $this->sign(['iss' => 'https://appleid.apple.com', 'aud' => 'com.other.app', 'sub' => '001234.abcd', 'email' => 'a@example.com'] + $this->times());

    $this->assertNull($this->validator()->verify('apple', $token));
  }

  public function testAppleTokenFromAnotherIssuerIsInvalid(): void
  {
    $token = $this->sign(['iss' => 'https://evil.example.com', 'aud' => self::APPLE_ID, 'sub' => '001234.abcd', 'email' => 'a@example.com'] + $this->times());

    $this->assertNull($this->validator()->verify('apple', $token));
  }

  public function testAppleTokenSignedWithAnUnknownKeyIsInvalid(): void
  {
    $token = $this->sign(['iss' => 'https://appleid.apple.com', 'aud' => self::APPLE_ID, 'sub' => '001234.abcd', 'email' => 'a@example.com'] + $this->times(), 'other-key');

    $this->assertNull($this->validator()->verify('apple', $token));
  }

  public function testAppleTokenWithoutTimestampClaimsIsInvalidWithoutWarning(): void
  {
    $token = $this->sign(['iss' => 'https://appleid.apple.com', 'aud' => self::APPLE_ID, 'sub' => '001234.abcd', 'email' => 'a@example.com']);

    $this->assertNull($this->validator()->verify('apple', $token));
  }

  public function testJwtDecodeReturnsNullOnMalformedPayloadJson(): void
  {
    $header = self::base64url('{"alg":"RS256","kid":"k1"}');
    $payload = self::base64url('{not-json');

    $this->assertNull(AuthenticationRequestValidator::jwt_decode($header.'.'.$payload.'.sig'));
  }

  public function testJwtDecodeReturnsNullWithoutDotSeparator(): void
  {
    $this->assertNull(AuthenticationRequestValidator::jwt_decode('not-a-jwt'));
  }

  public function testJwtDecodeReturnsNullForNonArrayJsonPayload(): void
  {
    $header = self::base64url('{"alg":"RS256"}');
    $payload = self::base64url('123');

    $this->assertNull(AuthenticationRequestValidator::jwt_decode($header.'.'.$payload.'.sig'));
  }

  public function testJwtDecodeHandlesUnpaddedBase64UrlSegmentsModFourTwo(): void
  {
    // '{"a":"bcde"}' has 12 bytes -> 16 base64 chars; '{"a":"bc"}' has 10 bytes -> 14 unpadded chars (len % 4 === 2)
    $header = self::base64url('{"a":"bc"}');
    $payload = self::base64url('{"x":"yz"}');
    $this->assertSame(2, strlen($header) % 4);

    $decoded = AuthenticationRequestValidator::jwt_decode($header.'.'.$payload.'.sig');

    $this->assertSame(['header' => ['a' => 'bc'], 'payload' => ['x' => 'yz']], $decoded);
  }

  private function validator(): AuthenticationRequestValidator
  {
    $details = openssl_pkey_get_details(self::$key);
    self::assertIsArray($details);
    $jwks = json_encode(['keys' => [[
      'kty' => 'RSA',
      'kid' => self::KID,
      'alg' => 'RS256',
      'use' => 'sig',
      'n' => self::base64url($details['rsa']['n']),
      'e' => self::base64url($details['rsa']['e']),
    ]]], JSON_THROW_ON_ERROR);
    $http = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $jwks)]))]);

    return new AuthenticationRequestValidator(self::GOOGLE_ID, self::APPLE_ID, $http);
  }

  /**
   * @param array<string, mixed> $claims
   */
  private function sign(array $claims, string $kid = self::KID): string
  {
    return JWT::encode($claims, self::$key, 'RS256', $kid);
  }

  /**
   * @return array{iat: int, exp: int}
   */
  private function times(bool $expired = false): array
  {
    return $expired ? ['iat' => time() - 7200, 'exp' => time() - 3600] : ['iat' => time() - 60, 'exp' => time() + 3600];
  }

  private static function base64url(string $data): string
  {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
  }
}
