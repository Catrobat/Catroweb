<?php

declare(strict_types=1);

namespace App\DB\EntityRepository\Project\Special;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Special\FeaturedProject;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<FeaturedProject>
 */
class FeaturedRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $managerRegistry)
  {
    parent::__construct($managerRegistry, FeaturedProject::class);
  }

  public function getFeaturedPrograms(?string $flavor, ?int $limit = 20, ?int $offset = 0, ?string $platform = null, ?string $max_version = null): mixed
  {
    $qb = $this->createQueryBuilder('e');

    $qb
      ->select('e')
      ->addSelect('project')
      ->where('e.active = true')
      ->setFirstResult($offset)
      ->setMaxResults($limit)
    ;
    $qb->orderBy('e.priority', \SortDirection::Descending);
    $qb->leftJoin('e.project', 'project');
    $this->addShowableCondition($qb);
    $qb = $this->addMaxVersionCondition($qb, $max_version);
    $qb = $this->addFeaturedExampleFlavorCondition($qb, $flavor);
    $qb = $this->addPlatformCondition($qb, $platform);

    return $qb->getQuery()->getResult();
  }

  /**
   * Keyset cursor query for featured projects ordered by priority DESC, id DESC.
   */
  public function getFeaturedProgramsKeyset(?string $flavor, int $limit, ?string $platform = null, ?string $max_version = null, ?int $cursor_priority = null, ?int $cursor_id = null, ?string $minor_id = null): array
  {
    $qb = $this->createQueryBuilder('e');
    $qb->select('e')->addSelect('project')
      ->where('e.active = true')
    ;
    $qb->leftJoin('e.project', 'project');
    $this->addShowableCondition($qb);
    if (null !== $minor_id) {
      // In the query, so limit + 1 still sees whether more rows exist
      $qb->andWhere('project.id IS NULL OR project.not_for_kids = 0 OR project.user = :minor_id')
        ->setParameter('minor_id', $minor_id)
      ;
    }
    $qb->orderBy('e.priority', \SortDirection::Descending)->addOrderBy('e.id', \SortDirection::Descending);
    $qb = $this->addMaxVersionCondition($qb, $max_version);
    $qb = $this->addFeaturedExampleFlavorCondition($qb, $flavor);
    $qb = $this->addPlatformCondition($qb, $platform);

    if (null !== $cursor_priority && null !== $cursor_id) {
      $qb->andWhere(
        '(e.priority < :cursor_priority) OR (e.priority = :cursor_priority AND e.id < :cursor_id)'
      )
        ->setParameter('cursor_priority', $cursor_priority)
        ->setParameter('cursor_id', $cursor_id)
      ;
    }

    $qb->setMaxResults($limit);

    return $qb->getQuery()->getResult();
  }

  public function isFeatured(Project $project): bool
  {
    $qb = $this->createQueryBuilder('e');
    $qb
      ->select('count(e.id)')
      ->where($qb->expr()->eq('e.project', ':project'))
      ->setParameter('project', $project)
    ;
    try {
      $count = intval($qb->getQuery()->getSingleScalarResult());

      return $count > 0;
    } catch (NonUniqueResultException|NoResultException) {
      return false;
    }
  }

  /**
   * An entry whose project is gone (deleted) shows only with a link of its own: without one it has nothing to show.
   */
  private function addShowableCondition(QueryBuilder $query_builder): void
  {
    $query_builder->andWhere("(project.id IS NULL AND e.url IS NOT NULL AND e.url <> '') OR (project.has_missing_files = false AND project.auto_hidden = false)");
  }

  private function addPlatformCondition(QueryBuilder $query_builder, ?string $platform = null): QueryBuilder
  {
    if (null !== $platform && '' !== trim($platform)) {
      if ('android' === $platform) {
        $query_builder
          ->andWhere($query_builder->expr()->eq('e.for_ios', ':for_ios'))
          ->setParameter('for_ios', false)
        ;
      } else {
        $query_builder
          ->andWhere($query_builder->expr()->eq('e.for_ios', ':for_ios'))
          ->setParameter('for_ios', true)
        ;
      }
    }

    return $query_builder;
  }

  private function addFeaturedExampleFlavorCondition(QueryBuilder $query_builder, ?string $flavor = null): QueryBuilder
  {
    if (null !== $flavor && '' !== trim($flavor)) {
      $where = 'fl.name = :name';
      $query_builder
        ->join('e.flavor', 'fl')
        ->andWhere($where)
        ->setParameter('name', $flavor)
      ;
    }

    return $query_builder;
  }

  private function addMaxVersionCondition(QueryBuilder $query_builder, ?string $max_version = null): QueryBuilder
  {
    if (null === $max_version || '' === $max_version) {
      return $query_builder;
    }

    $query_builder
      ->innerJoin(Project::class, 'p', Join::ON,
        $query_builder->expr()->eq('e.project', 'p')->__toString())
      ->andWhere($query_builder->expr()->lte('p.language_version', ':max_version'))
      ->setParameter('max_version', $max_version)
      ->addOrderBy('e.id', \SortDirection::Ascending)
      ->addOrderBy('e.priority', \SortDirection::Descending)
    ;

    return $query_builder;
  }
}
