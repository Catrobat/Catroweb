<?php

declare(strict_types=1);

namespace App\DB\EntityRepository\Project\Special;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Special\ExampleProject;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ExampleProject>
 */
class ExampleRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $managerRegistry)
  {
    parent::__construct($managerRegistry, ExampleProject::class);
  }

  /**
   * @return ExampleProject[]
   */
  public function getExampleProjects(bool $debug_build, ?string $flavor, ?int $limit = 20, ?int $offset = 0, ?string $platform = null, ?string $max_version = null, ?string $minor_id = null): array
  {
    $qb = $this->createQueryBuilder('e');

    $qb
      ->select('e')
      ->addSelect('project')
      ->where('e.active = true')
      ->andWhere($qb->expr()->isNotNull('e.project'))
      ->setFirstResult($offset)
      ->setMaxResults($limit)
    ;
    // The id is only a tie-breaker, so rows with the same priority keep a stable order between pages.
    $qb->orderBy('e.priority', \SortDirection::Descending);
    $qb->addOrderBy('e.id', \SortDirection::Ascending);
    $qb->leftJoin('e.project', 'project');
    $this->addPublicVisibilityConditions($qb, $debug_build, $minor_id);
    $qb = $this->addMaxVersionCondition($qb, $max_version);
    $qb = $this->addFeaturedExampleFlavorCondition($qb, $flavor);

    return $qb->getQuery()->getResult();
  }

  public function getExampleProjectsCount(bool $debug_build, ?string $flavor, ?string $max_version = null, ?string $minor_id = null): int
  {
    $qb = $this->createQueryBuilder('e');

    $qb
      ->select('count(e.id)')
      ->where('e.active = true')
      ->andWhere($qb->expr()->isNotNull('e.project'))
    ;
    $qb->leftJoin('e.project', 'project');
    $this->addPublicVisibilityConditions($qb, $debug_build, $minor_id);
    $qb = $this->addMaxVersionCondition($qb, $max_version);
    $qb = $this->addFeaturedExampleFlavorCondition($qb, $flavor);
    $qb->resetDQLPart('orderBy');

    try {
      $projects_count = $qb->getQuery()->getSingleScalarResult();
    } catch (NonUniqueResultException|NoResultException) {
      $projects_count = 0;
    }

    return (int) $projects_count;
  }

  /**
   * @throws NoResultException
   */
  public function isExample(Project $project): bool
  {
    $qb = $this->createQueryBuilder('e');
    $qb
      ->select('count(e.id)')
      ->where($qb->expr()->eq('e.project', ':project'))
      ->setParameter('project', $project)
    ;
    try {
      $count = $qb->getQuery()->getSingleScalarResult();

      return $count > 0;
    } catch (NonUniqueResultException) {
      return false;
    }
  }

  /**
   * The same rules as the other public project lists (ProjectRepository): hidden, private, debug and file-less
   * projects stay out, and a minor does not see other users' not-for-kids projects. In the query, so limit + 1
   * still sees whether more rows exist.
   */
  private function addPublicVisibilityConditions(QueryBuilder $query_builder, bool $debug_build, ?string $minor_id): void
  {
    $query_builder
      ->andWhere('project.visible = true')
      ->andWhere('project.auto_hidden = false')
      ->andWhere('project.private = false')
      ->andWhere('project.has_missing_files = false')
    ;

    if (!$debug_build) {
      $query_builder->andWhere('project.debug_build = false');
    }

    if (null !== $minor_id) {
      $query_builder
        ->andWhere('project.not_for_kids = 0 OR project.user = :minor_id')
        ->setParameter('minor_id', $minor_id)
      ;
    }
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
    if (null !== $max_version && '' !== $max_version) {
      $query_builder
        ->innerJoin(Project::class, 'p', Join::ON,
          $query_builder->expr()->eq('e.project', 'p')->__toString())
        ->andWhere($query_builder->expr()->lte('p.language_version', ':max_version'))
        ->setParameter('max_version', $max_version)
      ;
    }

    return $query_builder;
  }
}
