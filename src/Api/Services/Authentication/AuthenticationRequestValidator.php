<?php

declare(strict_types=1);

namespace App\Api\Services\Authentication;

use App\Api\Services\Base\AbstractRequestValidator;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class AuthenticationRequestValidator extends AbstractRequestValidator
{
  private const string GOOGLE_KEYS_URL = 'https://www.googleapis.com/oauth2/v3/certs';
  private const string APPLE_KEYS_URL = 'https://appleid.apple.com/auth/keys';

  /** Google signs ID tokens with either spelling of its issuer. */
  private const array GOOGLE_ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];

  public function __construct(
    #[Autowire('%env(string:GOOGLE_ID)%')]
    private readonly string $google_client_id,
    #[Autowire('%env(string:APPLE_ID)%')]
    private readonly string $apple_client_id,
    private readonly ClientInterface $http_client = new Client(),
  ) {
  }

  /**
   * Verifies the provider's ID token once and returns its normalized claims.
   *
   * @return array{id: mixed, email: mixed, name?: mixed, email_verified?: mixed}|null null when the token is invalid
   *
   * @throws \InvalidArgumentException when the provider is unknown
   * @throws GuzzleException
   * @throws \JsonException
   */
  public function verify(string $provider, string $id_token): ?array
  {
    return match ($provider) {
      'google' => $this->verifyGoogleIdToken($id_token),
      'apple' => $this->verifyAppleIdToken($id_token),
      default => throw new \InvalidArgumentException(sprintf('Unknown OAuth provider "%s"', $provider)),
    };
  }

  /**
   * @return array{id: mixed, email: mixed, name: mixed, email_verified: mixed}|null
   */
  private function verifyGoogleIdToken(string $id_token): ?array
  {
    try {
      $decoded = $this->decodeWithProviderKeys($id_token, self::GOOGLE_KEYS_URL);
    } catch (\Exception) {
      return null;
    }

    if (!$decoded instanceof \stdClass
      || !isset($decoded->exp, $decoded->aud, $decoded->iss)
      || $decoded->exp < time()
      || $decoded->aud !== $this->google_client_id
      || !in_array($decoded->iss, self::GOOGLE_ISSUERS, true)
      || empty($decoded->sub)) {
      return null;
    }

    return [
      'id' => $decoded->sub,
      'email' => $decoded->email ?? null,
      'name' => $decoded->name ?? null,
      'email_verified' => $decoded->email_verified ?? false,
    ];
  }

  /**
   * @return array{id: mixed, email: mixed, email_verified: mixed}|null
   *
   * @throws GuzzleException
   * @throws \JsonException
   */
  private function verifyAppleIdToken(string $id_token): ?array
  {
    $decoded = $this->decodeWithProviderKeys($id_token, self::APPLE_KEYS_URL);

    if (!$decoded instanceof \stdClass
      || !isset($decoded->exp, $decoded->iat, $decoded->aud, $decoded->iss)
      || $decoded->exp < time()
      || $decoded->iat > time()
      || $decoded->aud !== $this->apple_client_id
      || 'https://appleid.apple.com' !== $decoded->iss
      || empty($decoded->sub)
      || !isset($decoded->email)) {
      return null;
    }

    // Apple identifies the user by the standard `sub` claim; there is no `user_id` claim.
    return [
      'id' => $decoded->sub,
      'email' => $decoded->email,
      // Apple sends the flag as a boolean or as the string "true"
      'email_verified' => $decoded->email_verified ?? false,
    ];
  }

  /**
   * Downloads the provider's key set (only for a token that names a key) and verifies the token's signature with it.
   * firebase/php-jwt selects the key by `kid`, requires it to match the header's algorithm (RS256) and rejects an
   * expired or not-yet-valid token; the caller still has to check the claims `aud`, `iss` and `sub`.
   *
   * @return \stdClass|null null when the token is malformed, names an unknown key or fails verification
   *
   * @throws GuzzleException
   * @throws \JsonException
   */
  private function decodeWithProviderKeys(string $id_token, string $keys_url): ?\stdClass
  {
    $jwt = self::jwt_decode($id_token);
    if (null === $jwt || !isset($jwt['header']['kid'])) {
      return null;
    }

    $response = $this->http_client->request('GET', $keys_url);
    $key_set = json_decode($response->getBody()->getContents(), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($key_set)) {
      return null;
    }

    try {
      return JWT::decode($id_token, JWK::parseKeySet($key_set, 'RS256'));
    } catch (\Exception) {
      return null;
    }
  }

  public static function jwt_decode(string $id_token): ?array
  {
    $parts = explode('.', $id_token, 3);
    if (count($parts) < 2) {
      return null;
    }

    [$header, $payload] = $parts;

    $decoded_header = self::decodeBase64Url($header);
    $decoded_payload = self::decodeBase64Url($payload);
    if (null === $decoded_header || null === $decoded_payload) {
      return null;
    }

    try {
      $decoded_header_json = json_decode($decoded_header, true, 512, JSON_THROW_ON_ERROR);
      $decoded_payload_json = json_decode($decoded_payload, true, 512, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
      return null;
    }

    if (!is_array($decoded_header_json) || !is_array($decoded_payload_json)) {
      return null;
    }

    return ['header' => $decoded_header_json, 'payload' => $decoded_payload_json];
  }

  private static function decodeBase64Url(string $segment): ?string
  {
    $normalized = str_replace(['-', '_'], ['+', '/'], $segment);
    switch (strlen($normalized) % 4) {
      case 0:
        break;
      case 2:
        $normalized .= '==';
        break;
      case 3:
        $normalized .= '=';
        break;
      default:
        return null;
    }

    $decoded = base64_decode($normalized, true);

    return false === $decoded ? null : $decoded;
  }
}
