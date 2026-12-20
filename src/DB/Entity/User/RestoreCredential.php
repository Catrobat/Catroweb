<?php

declare(strict_types=1);

namespace App\DB\Entity\User;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An Android restore key (SHARE-620): a WebAuthn credential that signs the app back in after a device transfer or a
 * cloud restore. One account has one per installation. A row is never moved to another account; revoking keeps it, so
 * the credential id can't be registered again.
 */
#[ORM\Entity]
#[ORM\Table(name: 'restore_credential')]
#[ORM\UniqueConstraint(name: 'uniq_restore_credential_id', columns: ['credential_id'])]
#[ORM\Index(columns: ['user_id'], name: 'idx_restore_credential_user')]
class RestoreCredential
{
  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column(type: Types::INTEGER)]
  protected ?int $id = null;

  #[ORM\Column(name: 'revoked_at', type: 'utc_datetime', nullable: true)]
  private ?\DateTime $revoked_at = null;

  #[ORM\Column(name: 'last_used_at', type: 'utc_datetime', nullable: true)]
  private ?\DateTime $last_used_at = null;

  #[ORM\Column(name: 'created_at', type: 'utc_datetime')]
  private \DateTime $created_at;

  public function __construct(
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user,
    /** base64url, as the app sends it */
    #[ORM\Column(name: 'credential_id', type: Types::STRING, length: 255, options: ['collation' => 'utf8mb4_bin'])]
    private string $credential_id,
    /** The verified credential record (public key, user handle, flags) as the WebAuthn library serializes it */
    #[ORM\Column(name: 'record', type: Types::TEXT)]
    private string $record,
    /* When the registration began: a credentials change after that makes the key stale (RestoreCredentialService) */
    \DateTime $created_at,
  ) {
    $this->created_at = $created_at;
  }

  public function getUser(): User
  {
    return $this->user;
  }

  public function getCredentialId(): string
  {
    return $this->credential_id;
  }

  public function getRecord(): string
  {
    return $this->record;
  }

  public function getCreatedAt(): \DateTime
  {
    return $this->created_at;
  }

  public function isRevoked(): bool
  {
    return null !== $this->revoked_at;
  }

  public function revoke(): void
  {
    $this->revoked_at ??= new \DateTime('now', new \DateTimeZone('UTC'));
  }

  public function getLastUsedAt(): ?\DateTime
  {
    return $this->last_used_at;
  }

  public function markUsed(string $record): void
  {
    $this->record = $record;
    $this->last_used_at = new \DateTime('now', new \DateTimeZone('UTC'));
  }
}
