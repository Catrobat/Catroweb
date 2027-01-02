<?php

declare(strict_types=1);

namespace App\DB\EntityRepository;

use App\DB\Entity\FeaturedBanner;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<FeaturedBanner>
 */
class FeaturedBannerRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $managerRegistry)
  {
    parent::__construct($managerRegistry, FeaturedBanner::class);
  }

  /**
   * Keyset cursor query for active banners ordered by priority DESC, id DESC.
   *
   * @return FeaturedBanner[]
   */
  public function findActiveBannersKeyset(int $limit, ?int $cursor_priority = null, ?string $cursor_id = null, ?string $flavor = null, ?string $locale = null, ?string $minor_id = null): array
  {
    $qb = $this->createQueryBuilder('fb')
      ->select('fb')
      ->leftJoin('fb.project', 'p')
      ->leftJoin('fb.studio', 's')
      ->where('fb.active = true')
      ->andWhere('p.id IS NULL OR (p.has_missing_files = false AND p.auto_hidden = false)')
      ->andWhere('s.id IS NULL OR (s.is_enabled = true AND s.auto_hidden = false)')
      ->orderBy('fb.priority', \SortDirection::Descending)
      ->addOrderBy('fb.id', \SortDirection::Descending)
      ->setMaxResults($limit)
    ;

    if (null !== $minor_id) {
      // Minors can't open another user's not-for-kids project. In the query, so limit + 1 still finds more banners.
      $qb->andWhere('p.id IS NULL OR p.not_for_kids = 0 OR p.user = :minor_id')
        ->setParameter('minor_id', $minor_id)
      ;
    }

    if (null !== $cursor_priority && null !== $cursor_id) {
      $qb->andWhere(
        '(fb.priority < :cursor_priority) OR (fb.priority = :cursor_priority AND fb.id < :cursor_id)'
      )
        ->setParameter('cursor_priority', $cursor_priority)
        ->setParameter('cursor_id', $cursor_id)
      ;
    }

    $this->addFlavorFilter($qb, $flavor);
    $this->addLocaleFilter($qb, $locale);

    return $qb->getQuery()->getResult();
  }

  private function addFlavorFilter(\Doctrine\ORM\QueryBuilder $qb, ?string $flavor): void
  {
    if (null === $flavor || '' === $flavor) {
      return;
    }

    // JSON column: null = all flavors, otherwise must contain the flavor string
    $qb->andWhere('fb.flavors IS NULL OR fb.flavors LIKE :flavorPattern')
      ->setParameter('flavorPattern', '%"'.$flavor.'"%')
    ;
  }

  /**
   * Global banners (locales = null) are always included; a banner for `de`
   * matches `de` and `de_AT`, a banner for `de_AT` only `de_AT`. Unlike the
   * flavor filter, a null/unparsable locale means "global banners only".
   */
  private function addLocaleFilter(\Doctrine\ORM\QueryBuilder $qb, ?string $locale): void
  {
    $normalized = null !== $locale ? FeaturedBanner::normalizeLocale($locale) : null;
    if (null === $normalized) {
      $qb->andWhere('fb.locales IS NULL');

      return;
    }

    $qb->andWhere('fb.locales IS NULL OR fb.locales LIKE :localePattern OR fb.locales LIKE :languagePattern')
      ->setParameter('localePattern', '%"'.$normalized.'"%')
      ->setParameter('languagePattern', '%"'.explode('_', $normalized)[0].'"%')
    ;
  }
}
