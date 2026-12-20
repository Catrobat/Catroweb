<?php

declare(strict_types=1);

namespace App\Security\Authentication\RestoreCredentials;

use App\DB\Entity\User\RestoreCredential;
use App\DB\Entity\User\RestoreCredentialChallenge;
use App\DB\Entity\User\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Counter\CounterChecker;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Android Restore Credentials (SHARE-620): the app registers a WebAuthn "restore key" while signed in; after a device
 * transfer or cloud restore it signs the key's assertion silently and gets a fresh session of its own.
 *
 * Every verification failure is the same 401, so a caller can't tell an unknown key from a revoked one or a suspended
 * account. Nothing here logs request bodies or tokens.
 */
class RestoreCredentialService
{
  public const int CHALLENGE_TTL = 300;
  public const int HANDOFF_TTL = 60;
  private const string FAILED = 'Restore credential verification failed.';

  private readonly SerializerInterface $serializer;

  /**
   * @param list<string> $cert_fingerprints SHA-256 fingerprints of the app signing certificates, hex with or without colons
   */
  public function __construct(
    private readonly EntityManagerInterface $entity_manager,
    private readonly RestoreChallenges $challenges,
    #[Autowire('%env(RESTORE_CREDENTIALS_RP_ID)%')]
    private readonly string $rp_id,
    #[Autowire('%env(csv:RESTORE_CREDENTIALS_ANDROID_CERT_SHA256)%')]
    private readonly array $cert_fingerprints,
    #[Autowire('%kernel.secret%')]
    private readonly string $secret,
  ) {
    $this->serializer = new WebauthnSerializerFactory(AttestationStatementSupportManager::create())->create();
  }

  /**
   * The WebAuthn origins of the app: "android:apk-key-hash:" and the base64url SHA-256 of its signing certificate.
   *
   * @return list<string>
   */
  public function androidOrigins(): array
  {
    $origins = [];
    foreach ($this->cert_fingerprints as $fingerprint) {
      $hex = str_replace(':', '', trim($fingerprint));
      if (64 === \strlen($hex) && ctype_xdigit($hex)) {
        $origins[] = 'android:apk-key-hash:'.Base64UrlSafe::encodeUnpadded((string) hex2bin($hex));
      }
    }

    return $origins;
  }

  /**
   * @return array<string, mixed> PublicKeyCredentialCreationOptionsJSON
   */
  public function registrationOptions(User $user): array
  {
    $this->assertConfigured();
    $this->assertMayRegister($user);
    $challenge = $this->issueChallenge(RestoreChallenges::REGISTRATION, $user);

    $exclude = [];
    foreach ($this->entity_manager->getRepository(RestoreCredential::class)->findBy(['user' => $user]) as $credential) {
      $exclude[] = PublicKeyCredentialDescriptor::create(PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, Base64UrlSafe::decodeNoPadding($credential->getCredentialId()));
    }

    return $this->toArray($this->creationOptions($user, $challenge, $exclude));
  }

  /**
   * @return string the base64url credential id
   */
  public function register(User $user, string $json): string
  {
    $this->assertConfigured();
    $this->assertMayRegister($user);
    $response = $this->load($json)->response;
    if (!$response instanceof AuthenticatorAttestationResponse) {
      throw new BadRequestHttpException('Expected a registration response.');
    }

    $challenge = $this->challenges->consume(Base64UrlSafe::encodeUnpadded($response->clientDataJSON->challenge), RestoreChallenges::REGISTRATION, $user);
    if (null === $challenge) {
      throw $this->failed();
    }

    try {
      // Android creates restore keys without user interaction, so the presence flag is not required here. The request
      // is already authenticated by the account's bearer token and a challenge bound to that account.
      $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies()->conditionalCreateCeremony())
        ->check($response, $this->creationOptions($user, $challenge->getChallenge()), $this->rp_id)
      ;
    } catch (\Throwable) {
      throw $this->failed();
    }

    $credential_id = Base64UrlSafe::encodeUnpadded($record->publicKeyCredentialId);
    if (\strlen($credential_id) > 255) {
      throw $this->failed();
    }

    // Current account state for the staleness checks below, not what this request loaded before verifying.
    $this->entity_manager->refresh($user);
    $existing = $this->entity_manager->getRepository(RestoreCredential::class)->findOneBy(['credential_id' => $credential_id]);
    if (null !== $existing) {
      // The app retried a registration that was stored: fine. A key is never moved to another account, revived or
      // swapped for another public key.
      if ($existing->getUser()->getId() === $user->getId() && !$existing->isRevoked() && $this->mayStillSignIn($existing)
        && $this->unserializeRecord($existing->getRecord())->credentialPublicKey === $record->credentialPublicKey) {
        return $credential_id;
      }

      throw $this->failed();
    }

    try {
      $credential = new RestoreCredential($user, $credential_id, $this->serializeRecord($record), $this->issuedAt($challenge, self::CHALLENGE_TTL));
      // The account's credentials changed while this registration ran: the key would be stale at once.
      if (!$this->mayStillSignIn($credential)) {
        throw $this->failed();
      }

      $this->entity_manager->persist($credential);
      $this->entity_manager->flush();
    } catch (UniqueConstraintViolationException) {
      throw $this->failed();
    }

    return $credential_id;
  }

  /**
   * @return array{challenge: string, rpId: string, allowCredentials: list<never>, userVerification: string}
   */
  public function signInOptions(): array
  {
    $this->assertConfigured();

    return [
      'challenge' => $this->issueChallenge(RestoreChallenges::SIGN_IN),
      'rpId' => $this->rp_id,
      'allowCredentials' => [],
      'userVerification' => AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_DISCOURAGED,
    ];
  }

  /**
   * Verifies an assertion of a restore key. Only on success the caller may issue a session for the returned account.
   */
  public function signIn(string $json): User
  {
    $this->assertConfigured();
    $credential = $this->load($json);
    $response = $credential->response;
    if (!$response instanceof AuthenticatorAssertionResponse) {
      throw new BadRequestHttpException('Expected a sign-in response.');
    }

    $challenge = $this->challenges->consume(Base64UrlSafe::encodeUnpadded($response->clientDataJSON->challenge), RestoreChallenges::SIGN_IN);
    if (null === $challenge) {
      throw $this->failed();
    }

    $stored = $this->entity_manager->getRepository(RestoreCredential::class)->findOneBy(['credential_id' => Base64UrlSafe::encodeUnpadded($credential->rawId)]);
    if (null === $stored || $stored->isRevoked() || !$this->mayStillSignIn($stored)) {
      throw $this->failed();
    }

    // Restore keys run silently: the user-verified flag is unset (userVerification "discouraged"), presence is required.
    $options = PublicKeyCredentialRequestOptions::create(
      Base64UrlSafe::decodeNoPadding($challenge->getChallenge()),
      $this->rp_id,
      [],
      AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_DISCOURAGED,
    );

    try {
      // No user handle is passed in: the check then requires the assertion's user handle to be the key's own.
      $record = AuthenticatorAssertionResponseValidator::create($this->ceremonies()->requestCeremony())
        ->check($this->unserializeRecord($stored->getRecord()), $response, $options, $this->rp_id, null)
      ;
    } catch (\Throwable) {
      throw $this->failed();
    }

    // A revocation or password reset may have landed while this request verified: decide on the current rows.
    $this->entity_manager->refresh($stored);
    $this->entity_manager->refresh($stored->getUser());
    if ($stored->isRevoked() || !$this->mayStillSignIn($stored)) {
      throw $this->failed();
    }

    $stored->markUsed($this->serializeRecord($record));
    $this->entity_manager->flush();

    return $stored->getUser();
  }

  /**
   * Revokes the key if it is one of the account's. Silent otherwise, so nobody learns whether another account has it.
   */
  public function revoke(User $user, string $credential_id): void
  {
    $credential = $this->entity_manager->getRepository(RestoreCredential::class)->findOneBy(['credential_id' => $credential_id, 'user' => $user]);
    $credential?->revoke();
    $this->entity_manager->flush();
  }

  /**
   * A short-lived code the app's WebView hands to the app, bound to the app's PKCE challenge.
   */
  public function createHandoff(User $user, string $code_challenge): string
  {
    if (1 !== preg_match('/\A[A-Za-z0-9_-]{43}\z/', $code_challenge)) {
      throw new BadRequestHttpException('code_challenge must be a base64url SHA-256.');
    }

    if ($user->getProfileHidden()) {
      throw $this->failed();
    }

    $code = Base64UrlSafe::encodeUnpadded(random_bytes(32));
    $this->challenges->issue(hash('sha256', $code), RestoreChallenges::HANDOFF, self::HANDOFF_TTL, $user, $code_challenge);

    return $code;
  }

  public function redeemHandoff(string $code, string $code_verifier): User
  {
    if (1 !== preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $code_verifier)) {
      throw new BadRequestHttpException('code_verifier must follow RFC 7636.');
    }

    $handoff = $this->challenges->consume(hash('sha256', $code), RestoreChallenges::HANDOFF);
    $expected = Base64UrlSafe::encodeUnpadded(hash('sha256', $code_verifier, true));
    $user = $handoff?->getUser();
    if (null === $handoff || null === $user || !hash_equals((string) $handoff->getCodeChallenge(), $expected) || $user->getProfileHidden()) {
      throw $this->failed();
    }

    // A password reset or suspension after the web login ends the handoff, also while this request is running.
    $this->entity_manager->refresh($user);
    $changed_at = $user->getCredentialsChangedAt();
    if ($user->getProfileHidden() || (null !== $changed_at && $changed_at > $this->issuedAt($handoff, self::HANDOFF_TTL))) {
      throw $this->failed();
    }

    return $user;
  }

  /**
   * A key stops working when its account is suspended, or when the account's credentials changed after it was made
   * (password change or reset, suspension, sign-out everywhere): a stale backup must not bring the session back.
   * The key is revoked at that moment as well (PasswordSessionService); this check doesn't rely on that.
   */
  private function issuedAt(RestoreCredentialChallenge $challenge, int $ttl): \DateTime
  {
    return (clone $challenge->getExpiresAt())->modify(\sprintf('-%d seconds', $ttl));
  }

  // ponytail: timestamps have second precision, so a change in the very second a key's registration began doesn't stale
  // it; JWTDecodedEventListener has the same ceiling for tokens. A credentials generation counter if that ever matters.
  private function mayStillSignIn(RestoreCredential $credential): bool
  {
    $user = $credential->getUser();
    $changed_at = $user->getCredentialsChangedAt();

    return !$user->getProfileHidden() && (null === $changed_at || $credential->getCreatedAt() >= $changed_at);
  }

  /**
   * A suspended account may sign in on the web to appeal, but gets no key to come back with.
   */
  private function assertMayRegister(User $user): void
  {
    if ($user->getProfileHidden()) {
      throw $this->failed();
    }
  }

  private function assertConfigured(): void
  {
    if ('' === $this->rp_id || [] === $this->androidOrigins()) {
      throw new ServiceUnavailableHttpException(null, 'Restore credentials are not available.');
    }
  }

  private function issueChallenge(string $operation, ?User $user = null): string
  {
    $challenge = Base64UrlSafe::encodeUnpadded(random_bytes(32));
    $this->challenges->issue($challenge, $operation, self::CHALLENGE_TTL, $user);

    return $challenge;
  }

  /**
   * The same options for issuing and for verifying: only the challenge (and the excluded keys) differ.
   *
   * @param list<PublicKeyCredentialDescriptor> $exclude
   */
  private function creationOptions(User $user, string $challenge, array $exclude = []): PublicKeyCredentialCreationOptions
  {
    $name = (string) $user->getUsername();

    return PublicKeyCredentialCreationOptions::create(
      PublicKeyCredentialRpEntity::create('Catrobat', $this->rp_id),
      PublicKeyCredentialUserEntity::create($name, $this->userHandle($user), $name),
      Base64UrlSafe::decodeNoPadding($challenge),
      [PublicKeyCredentialParameters::createPk(-7)],
      AuthenticatorSelectionCriteria::create(
        null,
        AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
        AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
      ),
      PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
      $exclude,
      self::CHALLENGE_TTL * 1000,
    );
  }

  /**
   * Opaque and stable per account (32 bytes): it reveals neither the user id nor the name.
   */
  private function userHandle(User $user): string
  {
    return hash_hmac('sha256', 'restore-credential:'.$user->getId(), $this->secret, true);
  }

  private function ceremonies(): CeremonyStepManagerFactory
  {
    $factory = new CeremonyStepManagerFactory();
    $factory->setAllowedOrigins($this->androidOrigins());
    // A restore key is copied, not re-created, on every transfer, so its signature counter can't be trusted to grow.
    $factory->setCounterChecker(new class implements CounterChecker {
      #[\Override]
      public function check(CredentialRecord $credentialRecord, int $currentCounter): void
      {
      }
    });

    return $factory;
  }

  private function load(string $json): PublicKeyCredential
  {
    try {
      return $this->serializer->deserialize($json, PublicKeyCredential::class, 'json');
    } catch (\Throwable) {
      throw new BadRequestHttpException('The body is not a WebAuthn credential.');
    }
  }

  private function failed(): UnauthorizedHttpException
  {
    return new UnauthorizedHttpException('', self::FAILED);
  }

  private function serializeRecord(CredentialRecord $record): string
  {
    return $this->serializer->serialize($record, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true, JsonEncode::OPTIONS => \JSON_THROW_ON_ERROR]);
  }

  private function unserializeRecord(string $json): CredentialRecord
  {
    return $this->serializer->deserialize($json, CredentialRecord::class, 'json');
  }

  /**
   * @return array<string, mixed>
   */
  private function toArray(PublicKeyCredentialCreationOptions $options): array
  {
    /* @var array<string, mixed> */
    return json_decode($this->serializer->serialize($options, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true, JsonEncode::OPTIONS => \JSON_THROW_ON_ERROR]), true, 512, \JSON_THROW_ON_ERROR);
  }
}
