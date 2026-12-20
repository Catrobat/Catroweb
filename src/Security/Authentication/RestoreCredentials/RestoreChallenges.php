<?php

declare(strict_types=1);

namespace App\Security\Authentication\RestoreCredentials;

use App\DB\Entity\User\RestoreCredentialChallenge;
use App\DB\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Single-use challenges in the database, shared by every web server. Using one deletes its row, and only the request
 * whose DELETE removed the row may go on: of two requests racing with the same challenge, exactly one wins.
 */
class RestoreChallenges
{
  public const string REGISTRATION = 'registration';
  public const string SIGN_IN = 'sign_in';
  public const string HANDOFF = 'handoff';

  public function __construct(
    private readonly EntityManagerInterface $entity_manager,
  ) {
  }

  public function issue(string $challenge, string $operation, int $ttl, ?User $user = null, ?string $code_challenge = null): void
  {
    $now = new \DateTime('now', new \DateTimeZone('UTC'));
    // ponytail: expired rows are swept on every issue; a cron job if this table ever gets hot.
    $this->entity_manager->createQueryBuilder()
      ->delete(RestoreCredentialChallenge::class, 'c')
      ->where('c.expires_at < :now')
      ->setParameter('now', $now, 'utc_datetime')
      ->getQuery()
      ->execute()
    ;

    $expires_at = (clone $now)->modify(\sprintf('+%d seconds', $ttl));
    $this->entity_manager->persist(new RestoreCredentialChallenge($challenge, $operation, $expires_at, $user, $code_challenge));
    $this->entity_manager->flush();
  }

  /**
   * Uses up a challenge. Null when it is unknown, expired, already used, or issued for another operation or account.
   * A challenge of the right operation and account is used up even if the request fails later on.
   */
  public function consume(string $challenge, string $operation, ?User $user = null): ?RestoreCredentialChallenge
  {
    $row = $this->entity_manager->find(RestoreCredentialChallenge::class, $challenge);
    if (!$row instanceof RestoreCredentialChallenge || $row->getOperation() !== $operation) {
      return null;
    }

    if (null !== $user && $row->getUser()?->getId() !== $user->getId()) {
      return null;
    }

    $this->entity_manager->detach($row);
    $deleted = $this->entity_manager->createQueryBuilder()
      ->delete(RestoreCredentialChallenge::class, 'c')
      ->where('c.challenge = :challenge')
      ->andWhere('c.expires_at >= :now')
      ->setParameter('challenge', $challenge)
      ->setParameter('now', new \DateTime('now', new \DateTimeZone('UTC')), 'utc_datetime')
      ->getQuery()
      ->execute()
    ;

    return 1 === $deleted ? $row : null;
  }
}
