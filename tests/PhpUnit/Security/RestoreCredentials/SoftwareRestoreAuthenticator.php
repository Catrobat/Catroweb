<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security\RestoreCredentials;

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use ParagonIE\ConstantTime\Base64UrlSafe;

/**
 * A software stand-in for Google Play services' restore-key authenticator: a real ES256 key pair that answers WebAuthn
 * creation and request options with the JSON Android's Credential Manager produces. Nothing about verification is
 * mocked; tests tamper with the output to see the server reject it.
 */
final class SoftwareRestoreAuthenticator
{
  private const int FLAG_USER_PRESENT = 0x01;
  private const int FLAG_BACKUP_ELIGIBLE = 0x08;
  private const int FLAG_BACKED_UP = 0x10;
  private const int FLAG_ATTESTED_DATA = 0x40;

  public readonly string $credential_id;

  private readonly \OpenSSLAsymmetricKey $key;

  private ?string $user_handle = null;

  public function __construct(
    /** "android:apk-key-hash:..." of the app's signing certificate */
    private string $origin,
    /* Raw credential id; a fresh random one by default */
    ?string $credential_id = null,
  ) {
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => \OPENSSL_KEYTYPE_EC]);
    \assert($key instanceof \OpenSSLAsymmetricKey);
    $this->key = $key;
    $this->credential_id = $credential_id ?? random_bytes(16);
  }

  public static function originFor(string $fingerprint): string
  {
    return 'android:apk-key-hash:'.Base64UrlSafe::encodeUnpadded((string) hex2bin(str_replace(':', '', $fingerprint)));
  }

  public function credentialIdBase64Url(): string
  {
    return Base64UrlSafe::encodeUnpadded($this->credential_id);
  }

  /**
   * @param array<string, mixed> $options PublicKeyCredentialCreationOptionsJSON
   *
   * @return array<string, mixed> CreateRestoreCredentialResponse.responseJson
   */
  public function create(array $options): array
  {
    \assert(\is_array($options['rp']) && \is_array($options['user']) && \is_string($options['challenge']));
    \assert(\is_string($options['rp']['id']) && \is_string($options['user']['id']));
    $this->user_handle = $options['user']['id'];

    $details = openssl_pkey_get_details($this->key);
    \assert(\is_array($details));
    $cose_key = MapObject::create()
      ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
      ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
      ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
      ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad((string) $details['ec']['x'], 32, "\0", \STR_PAD_LEFT)))
      ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad((string) $details['ec']['y'], 32, "\0", \STR_PAD_LEFT)))
    ;
    $attested = str_repeat("\0", 16).pack('n', \strlen($this->credential_id)).$this->credential_id.(string) $cose_key;
    $auth_data = $this->authenticatorData($options['rp']['id'], self::FLAG_USER_PRESENT | self::FLAG_ATTESTED_DATA).$attested;

    $attestation_object = MapObject::create()
      ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
      ->add(TextStringObject::create('attStmt'), MapObject::create())
      ->add(TextStringObject::create('authData'), ByteStringObject::create($auth_data))
    ;

    return [
      'id' => $this->credentialIdBase64Url(),
      'rawId' => $this->credentialIdBase64Url(),
      'type' => 'public-key',
      'authenticatorAttachment' => 'platform',
      'response' => [
        'clientDataJSON' => Base64UrlSafe::encodeUnpadded($this->clientData('webauthn.create', $options['challenge'])),
        'attestationObject' => Base64UrlSafe::encodeUnpadded((string) $attestation_object),
        'transports' => ['internal', 'hybrid'],
      ],
      'clientExtensionResults' => new \stdClass(),
    ];
  }

  /**
   * @param array<string, mixed> $options PublicKeyCredentialRequestOptionsJSON
   *
   * @return array<string, mixed> RestoreCredential.authenticationResponseJson
   */
  public function get(array $options, bool $user_present = true): array
  {
    \assert(\is_string($options['rpId']) && \is_string($options['challenge']) && null !== $this->user_handle);
    // The silent restore flow: user present, never user verified (no biometric or PIN prompt).
    $auth_data = $this->authenticatorData($options['rpId'], $user_present ? self::FLAG_USER_PRESENT : 0);
    $client_data = $this->clientData('webauthn.get', $options['challenge']);
    openssl_sign($auth_data.hash('sha256', $client_data, true), $signature, $this->key, \OPENSSL_ALGO_SHA256);

    return [
      'id' => $this->credentialIdBase64Url(),
      'rawId' => $this->credentialIdBase64Url(),
      'type' => 'public-key',
      'authenticatorAttachment' => 'platform',
      'response' => [
        'clientDataJSON' => Base64UrlSafe::encodeUnpadded($client_data),
        'authenticatorData' => Base64UrlSafe::encodeUnpadded($auth_data),
        'signature' => Base64UrlSafe::encodeUnpadded($signature),
        'userHandle' => $this->user_handle,
      ],
      'clientExtensionResults' => new \stdClass(),
    ];
  }

  public function withOrigin(string $origin): void
  {
    $this->origin = $origin;
  }

  public function withUserHandle(string $user_handle): void
  {
    $this->user_handle = $user_handle;
  }

  private function authenticatorData(string $rp_id, int $flags): string
  {
    $flags |= self::FLAG_BACKUP_ELIGIBLE | self::FLAG_BACKED_UP;

    return hash('sha256', $rp_id, true).\chr($flags & 0xFF).pack('N', 0);
  }

  private function clientData(string $type, string $challenge): string
  {
    return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'androidPackageName' => 'org.catrobat.catroid'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
  }
}
