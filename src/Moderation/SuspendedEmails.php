<?php

declare(strict_types=1);

namespace App\Moderation;

use App\DB\Entity\User\User;
use App\Utils\CanonicalFieldsUpdater;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Events;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps a suspension in force after the account was deleted, whichever way it was deleted: its email cannot be used
 * for an account for RETENTION. Only a keyed hash of the email is stored; the privacy policy names the retention.
 */
#[AsEntityListener(event: Events::postRemove, method: 'remember', entity: User::class)]
readonly class SuspendedEmails
{
  public const string RETENTION = '12 months';

  public function __construct(
    private Connection $connection,
    private CanonicalFieldsUpdater $canonical_fields_updater,
    #[Autowire('%kernel.secret%')]
    private string $secret,
  ) {
  }

  /** Runs in the transaction of the deletion. */
  public function remember(User $user): void
  {
    $email = $user->getEmail();
    // An unverified email may belong to somebody else, who must not be locked out.
    if (!$user->getProfileHidden() || !$user->isVerified() || null === $email) {
      return;
    }

    $hash = $this->hash($email);
    $this->connection->delete('suspended_email', ['email_hash' => $hash]);
    $this->connection->insert('suspended_email', ['email_hash' => $hash, 'expires_at' => self::now('+'.self::RETENTION)]);
  }

  public function contains(string $email): bool
  {
    return false !== $this->connection->fetchOne(
      'SELECT 1 FROM suspended_email WHERE email_hash = ? AND expires_at > ?', [$this->hash($email), self::now()]
    );
  }

  public function deleteExpired(): void
  {
    $this->connection->executeStatement('DELETE FROM suspended_email WHERE expires_at <= ?', [self::now()]);
  }

  private function hash(string $email): string
  {
    return hash_hmac('sha256', 'suspended-email:'.$this->canonical_fields_updater->canonicalizeEmail(trim($email)), $this->secret);
  }

  private static function now(string $modifier = 'now'): string
  {
    return new \DateTimeImmutable($modifier, new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
  }
}
