<?php

declare(strict_types=1);

namespace App\Moderation;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Moderation\ContentModerationActionRepository;
use App\DB\EntityRepository\Moderation\ContentReportRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;

class TrustScoreCalculator
{
  private const float MAX_BASE_SCORE = 2.0;
  private const float MAX_ACTIVITY_SCORE = 3.0;
  private const float MIN_ACCURACY_SCORE = -5.0;
  private const float MAX_ACCURACY_SCORE = 5.0;
  private const float ROLE_BONUS = 100.0;
  private const float VERIFIED_BONUS = 0.5;
  private const float PROBATION_PENALTY_PER_HIDE = -1.0;
  private const float MAX_PROBATION_PENALTY = -3.0;
  private const int PROBATION_WINDOW_DAYS = 90;
  private const int CACHE_TTL = 900; // 15 minutes
  private const string CACHE_PREFIX = 'trust_score_';

  public function __construct(
    private readonly ContentReportRepository $report_repository,
    private readonly CacheItemPoolInterface $cache,
    private readonly ContentModerationActionRepository $action_repository,
    private readonly EntityManagerInterface $entity_manager,
  ) {
  }

  public function calculate(User $user): float
  {
    $user_id = $this->requireUserId($user);
    $cache_key = self::CACHE_PREFIX.$user_id;

    $item = $this->cache->getItem($cache_key);
    if ($item->isHit()) {
      return (float) $item->get();
    }

    $score = $this->computeScore($user, $user_id);

    $item->set($score);
    $item->expiresAfter(self::CACHE_TTL);
    $this->cache->save($item);

    return $score;
  }

  public function invalidate(User $user): void
  {
    $this->cache->deleteItem(self::CACHE_PREFIX.$this->requireUserId($user));
  }

  private function requireUserId(User $user): string
  {
    $user_id = $user->getId();
    if (null === $user_id) {
      throw new \LogicException('Cannot compute trust score for a user without an ID.');
    }

    return $user_id;
  }

  private function computeScore(User $user, string $user_id): float
  {
    $base = $this->computeBaseScore($user);
    $activity = $this->computeActivityScore($user_id);
    $accuracy = $this->computeAccuracyScore($user_id);
    $role_bonus = $this->computeRoleBonus($user);
    $verified_bonus = $this->computeVerifiedBonus($user);
    $probation_penalty = $this->computeProbationPenalty($user_id);

    return max(0.0, $base + $activity + $accuracy + $role_bonus + $verified_bonus + $probation_penalty);
  }

  private function computeBaseScore(User $user): float
  {
    $created_at = $user->getCreatedAt();
    if (!$created_at instanceof \DateTimeInterface) {
      return 0.0;
    }

    $now = new \DateTime();
    if ($now < $created_at) {
      return 0.0;
    }

    $age_days = (int) $now->diff($created_at)->days;

    return min($age_days / 365.0, self::MAX_BASE_SCORE);
  }

  /**
   * Deleted and hidden content earns no trust. Its rows stay in the database, so they have to be left out here.
   */
  private function computeActivityScore(string $user_id): float
  {
    /** @var array{project_count: int|string, comment_count: int|string, follower_count: int|string} $counts */
    $counts = $this->entity_manager->createQueryBuilder()
      ->select(
        '(SELECT COUNT(p.id) FROM '.Project::class.' p WHERE p.user = :uid AND p.visible = true AND p.auto_hidden = false) AS project_count',
        '(SELECT COUNT(c.id) FROM '.UserComment::class.' c WHERE c.user = :uid AND c.is_deleted = false AND c.auto_hidden = false) AS comment_count',
        '(SELECT COUNT(f.id) FROM '.User::class.' f JOIN f.following u WHERE u.id = :uid) AS follower_count',
      )
      ->from(User::class, 'dummy')
      ->where('dummy.id = :uid')
      ->setParameter('uid', $user_id)
      ->getQuery()
      ->getSingleResult()
    ;

    $score = ((int) $counts['project_count'] * 0.3)
      + ((int) $counts['comment_count'] * 0.05)
      + ((int) $counts['follower_count'] * 0.02);

    return min($score, self::MAX_ACTIVITY_SCORE);
  }

  private function computeAccuracyScore(string $user_id): float
  {
    $counts = $this->report_repository->getWeightedReportAccuracy($user_id);

    $score = ($counts['accepted'] * 1.5) - ($counts['rejected'] * 2.0);

    return max(self::MIN_ACCURACY_SCORE, min($score, self::MAX_ACCURACY_SCORE));
  }

  private function computeRoleBonus(User $user): float
  {
    if ($user->hasRole('ROLE_MODERATOR') || $user->hasRole('ROLE_ADMIN') || $user->hasRole('ROLE_SUPER_ADMIN')) {
      return self::ROLE_BONUS;
    }

    return 0.0;
  }

  private function computeVerifiedBonus(User $user): float
  {
    return $user->isVerified() ? self::VERIFIED_BONUS : 0.0;
  }

  private function computeProbationPenalty(string $user_id): float
  {
    $count = $this->action_repository->countRecentAutoHidesForUser(
      $user_id,
      self::PROBATION_WINDOW_DAYS
    );

    if (0 === $count) {
      return 0.0;
    }

    return max(self::MAX_PROBATION_PENALTY, self::PROBATION_PENALTY_PER_HIDE * $count);
  }
}
