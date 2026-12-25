<?php

declare(strict_types=1);

namespace App\DB\Entity\Moderation;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The email of a suspended account that was deleted, as a keyed hash. Read and written by App\Moderation\SuspendedEmails.
 */
#[ORM\Entity]
#[ORM\Table(name: 'suspended_email')]
#[ORM\Index(columns: ['expires_at'], name: 'idx_suspended_email_expires')]
class SuspendedEmail
{
  public function __construct(
    #[ORM\Id]
    #[ORM\Column(name: 'email_hash', type: Types::STRING, length: 64)]
    private string $email_hash,
    #[ORM\Column(name: 'expires_at', type: 'utc_datetime')]
    private \DateTime $expires_at,
  ) {
  }

  public function getEmailHash(): string
  {
    return $this->email_hash;
  }

  public function getExpiresAt(): \DateTime
  {
    return $this->expires_at;
  }
}
