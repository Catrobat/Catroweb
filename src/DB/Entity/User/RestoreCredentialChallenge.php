<?php

declare(strict_types=1);

namespace App\DB\Entity\User;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A single-use challenge of a restore-credential ceremony, or a WebView handoff code (SHARE-620). It lives in the
 * database, not the session: the app's API calls have no session, and deleting the row is the atomic "use it once".
 */
#[ORM\Entity]
#[ORM\Table(name: 'restore_credential_challenge')]
#[ORM\Index(columns: ['expires_at'], name: 'idx_restore_credential_challenge_expires')]
class RestoreCredentialChallenge
{
  public function __construct(
    /** base64url WebAuthn challenge; for a handoff the SHA-256 of the code, never the code itself */
    #[ORM\Id]
    #[ORM\Column(name: 'challenge', type: Types::STRING, length: 64, options: ['collation' => 'utf8mb4_bin'])]
    private string $challenge,
    #[ORM\Column(name: 'operation', type: Types::STRING, length: 16)]
    private string $operation,
    #[ORM\Column(name: 'expires_at', type: 'utc_datetime')]
    private \DateTime $expires_at,
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?User $user = null,
    /** PKCE S256 code challenge of a handoff */
    #[ORM\Column(name: 'code_challenge', type: Types::STRING, length: 43, nullable: true, options: ['collation' => 'utf8mb4_bin'])]
    private ?string $code_challenge = null,
  ) {
  }

  public function getChallenge(): string
  {
    return $this->challenge;
  }

  public function getExpiresAt(): \DateTime
  {
    return $this->expires_at;
  }

  public function getOperation(): string
  {
    return $this->operation;
  }

  public function getUser(): ?User
  {
    return $this->user;
  }

  public function getCodeChallenge(): ?string
  {
    return $this->code_challenge;
  }
}
