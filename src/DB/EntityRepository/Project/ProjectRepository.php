<?php

declare(strict_types=1);

namespace App\DB\EntityRepository\Project;

use App\Admin\System\FeatureFlag\FeatureFlagManager;
use App\DB\Entity\Project\Extension;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\ProjectBrickUsage;
use App\DB\Entity\Project\ProjectLike;
use App\DB\Entity\Project\Scratch\ScratchProjectRemixRelation;
use App\DB\Entity\User\Comment\UserComment;
use App\Utils\ElasticsearchPagination;
use App\Utils\RequestHelper;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Elastica\Query;
use Elastica\Query\BoolQuery;
use Elastica\Query\MatchQuery;
use FOS\ElasticaBundle\Finder\TransformedFinder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @extends ServiceEntityRepository<Project>
 */
class ProjectRepository extends ServiceEntityRepository
{
  private const int SIMILAR_EXTENSION_WEIGHT = 12;

  private const int SIMILAR_TAG_WEIGHT = 8;

  private const int SIMILAR_BRICK_WEIGHT = 2;

  /** Bounds fanout on massive projects while keeping the rarest discriminating brick types. */
  private const int MAX_SIMILAR_BRICK_TYPES = 20;

  public function __construct(
    ManagerRegistry $managerRegistry,
    protected RequestHelper $app_request,
    protected FeatureFlagManager $feature_flag_manager,
    #[Autowire(service: 'fos_elastica.finder.app_program')]
    private readonly TransformedFinder $program_finder,
  ) {
    parent::__construct($managerRegistry, Project::class);
  }

  public function getProjectByUserID(string $user_id, bool $include_private = false): array
  {
    $query_builder = $this->createQueryBuilder('e');
    $query_builder
      ->addSelect('u')
      ->leftJoin('e.user', 'u')
      ->where($query_builder->expr()->eq('e.user', $query_builder->expr()->literal($user_id)))
    ;

    $query_builder = $this->excludeInvisibleProjects($query_builder);
    $query_builder = $this->excludeDebugProjects($query_builder);

    if (!$include_private) {
      $query_builder = $this->excludePrivateProjects($query_builder);
    }

    return $query_builder->getQuery()->getResult();
  }

  /**
   * Asks the database, not a loaded entity: another request may just have hidden the project. A deleted row is hidden too.
   */
  public function isHidden(string $id): bool
  {
    return 0 === $this->count(['id' => $id, 'visible' => true, 'auto_hidden' => false]);
  }

  /**
   * @param bool $include_debug debug-build uploads too; the caller decides who may see them
   */
  public function getProjectByID(string $program_id, bool $include_private = false, bool $include_debug = false): array
  {
    $query_builder = $this->createQueryBuilder('e');
    $query_builder
      ->addSelect('u')
      ->leftJoin('e.user', 'u')
      ->where($query_builder->expr()->eq('e.id', $query_builder->expr()->literal($program_id)))
    ;

    $query_builder = $this->excludeInvisibleProjects($query_builder);
    if (!$include_debug) {
      $query_builder = $this->excludeDebugProjects($query_builder);
    }

    if (!$include_private) {
      $query_builder = $this->excludePrivateProjects($query_builder);
    }

    return $query_builder->getQuery()->getResult();
  }

  public function getProjects(?string $flavor = null, string $max_version = '', int $limit = 20, int $offset = 0, string $order_by = '', string $order = 'DESC', ?string $minor_id = null): array
  {
    if ($this->feature_flag_manager->isEnabled('GET_projects_elastica')) {
      $bool_query = new BoolQuery();
      $this->excludeUnavailableAndPrivateProjectsElastica($bool_query, $flavor, $max_version);
      $query = $this->buildElasticaQuery($bool_query, $order_by, $order);

      return ElasticsearchPagination::find($this->program_finder, $query, $limit, $offset);
    }

    $query_builder = $this->createQueryAllBuilder();
    $query_builder = $this->excludeUnavailableAndPrivateProjects($query_builder, $flavor, $max_version);
    $this->excludeNotForKidsOfOthers($query_builder, $minor_id);
    $query_builder = $this->setPagination($query_builder, $limit, $offset);
    $query_builder = $this->setOrderBy($query_builder, $order_by, $order);

    return $query_builder->getQuery()->getResult();
  }

  public function countProjects(?string $flavor = null, string $max_version = ''): int
  {
    $query_builder = $this->createQueryCountBuilder();
    $query_builder = $this->excludeUnavailableAndPrivateProjects($query_builder, $flavor, $max_version);

    return $this->getQueryCount($query_builder);
  }

  /**
   * @throws \DateMalformedStringException
   */
  public function getTrendingProjects(?string $flavor = null, string $max_version = '', int $limit = 20, int $offset = 0, string $order_by = '', string $order = 'DESC', ?string $minor_id = null): array
  {
    $now = new \DateTime('now', new \DateTimeZone('UTC'));
    $time_for_check = $now->sub(new \DateInterval('P7D'))->format('Y-m-d H:i:s');
    if ($this->feature_flag_manager->isEnabled('GET_projects_elastica')) {
      $bool_query = new BoolQuery();
      $this->excludeUnavailableAndPrivateProjectsElastica($bool_query, $flavor, $max_version);
      $should_query = new BoolQuery();
      $should_query->addShould(new Query\Range('uploaded_at', ['gte' => $time_for_check]));
      $should_query->addShould(new Query\Range('last_modified_at', ['gte' => $time_for_check]));
      $bool_query->addMust($should_query);
      $query = $this->buildElasticaQuery($bool_query, $order_by, $order);

      return ElasticsearchPagination::find($this->program_finder, $query, $limit, $offset);
    }

    $query_builder = $this->createQueryAllBuilder();
    $query_builder = $this->excludeUnavailableAndPrivateProjects($query_builder, $flavor, $max_version);
    $this->excludeNotForKidsOfOthers($query_builder, $minor_id);
    $query_builder = $this->setPagination($query_builder, $limit, $offset);
    $query_builder = $this->setOrderBy($query_builder, $order_by, $order);

    $date_time_delta_7_days = $query_builder->expr()->literal($time_for_check);
    $left_or = $query_builder->expr()->gte('e.uploaded_at', $date_time_delta_7_days);
    $right_or = $query_builder->expr()->gte('e.last_modified_at', $date_time_delta_7_days);
    $query_builder->andWhere($query_builder->expr()->orX($left_or, $right_or));

    return $query_builder->getQuery()->getResult();
  }

  public function getScratchRemixProjects(?string $flavor = null, string $max_version = '', int $limit = 20, int $offset = 0, ?string $minor_id = null): array
  {
    $qb = $this->createQueryAllBuilder();
    $qb = $this->excludeUnavailableAndPrivateProjects($qb, $flavor, $max_version);
    $this->excludeNotForKidsOfOthers($qb, $minor_id);
    $qb = $this->setPagination($qb, $limit, $offset);
    $qb = $this->setOrderBy($qb, 'views');
    $this->onlyScratchRemixes($qb);

    return $qb->getQuery()->getResult();
  }

  public function countScratchRemixProjects(?string $flavor = null, string $max_version = ''): int
  {
    $qb = $this->createQueryCountBuilder();
    $qb = $this->excludeUnavailableAndPrivateProjects($qb, $flavor, $max_version);
    $this->onlyScratchRemixes($qb);

    return $this->getQueryCount($qb);
  }

  /**
   * EXISTS instead of a join: a remix with several Scratch originals would fill several rows of a page.
   */
  private function onlyScratchRemixes(QueryBuilder $qb): void
  {
    $qb->andWhere($qb->expr()->exists('SELECT 1 FROM '.ScratchProjectRemixRelation::class.' rp WHERE rp.catrobat_child = e'));
  }

  public function getPublicUserProjects(string $user_id, ?string $flavor, string $max_version, ?int $limit, ?int $offset): array
  {
    $qb = $this->createQueryAllBuilder();
    $qb = $this->excludeUnavailableAndPrivateProjects($qb, $flavor, $max_version);
    $qb = $this->setPagination($qb, $limit, $offset);
    $qb = $this->setOrderBy($qb, 'uploaded_at');
    $qb
      ->andWhere($qb->expr()->eq('e.user', ':user_id'))
      ->setParameter('user_id', $user_id)
    ;

    return $qb->getQuery()->getResult();
  }

  public function countPublicUserProjects(string $user_id, ?string $flavor = null, string $max_version = '', ?string $minor_id = null): int
  {
    $qb = $this->createQueryCountBuilder();
    $qb = $this->excludeUnavailableAndPrivateProjects($qb, $flavor, $max_version);
    $this->excludeNotForKidsOfOthers($qb, $minor_id);
    $qb
      ->andWhere($qb->expr()->eq('e.user', ':user_id'))
      ->setParameter('user_id', $user_id)
    ;

    return $this->getQueryCount($qb);
  }

  public function getUserProjectsIncludingPrivateOnes(string $user_id, ?string $flavor, string $max_version, ?int $limit, ?int $offset): array
  {
    $qb = $this->createQueryAllBuilder();
    // The owner's own list: their debug-build uploads are theirs to see, whichever client asks.
    $qb = $this->excludeUnavailableProjects($qb, $flavor, $max_version, 'e', true);
    $qb = $this->setPagination($qb, $limit, $offset);
    $qb = $this->setOrderBy($qb, 'uploaded_at');
    $qb
      ->andWhere($qb->expr()->eq('e.user', ':user_id'))
      ->setParameter('user_id', $user_id)
    ;

    return $qb->getQuery()->getResult();
  }

  public function countUserProjectsIncludingPrivateOnes(string $user_id, ?string $flavor = null, string $max_version = ''): int
  {
    $qb = $this->createQueryCountBuilder();
    // The owner's own list: their debug-build uploads are theirs to see, whichever client asks.
    $qb = $this->excludeUnavailableProjects($qb, $flavor, $max_version, 'e', true);
    $qb
      ->andWhere($qb->expr()->eq('e.user', ':user_id'))
      ->setParameter('user_id', $user_id)
    ;

    return $this->getQueryCount($qb);
  }

  public function getMoreProjectsFromUser(string $user_id, string $project_id, ?string $flavor = null, string $max_version = '', ?int $limit = 20, ?int $offset = 0): array
  {
    $qb = $this->createQueryAllBuilder();
    $qb = $this->excludeUnavailableAndPrivateProjects($qb, $flavor, $max_version);
    $qb = $this->setPagination($qb, $limit, $offset);
    $qb = $this->setOrderBy($qb, 'uploaded_at');
    $qb
      ->andWhere($qb->expr()->eq('e.user', ':user_id'))
      ->setParameter('user_id', $user_id)
      ->andWhere($qb->expr()->neq('e.id', ':project_id'))
      ->setParameter('project_id', $project_id)
    ;

    return $qb->getQuery()->getResult();
  }

  // -------------------------------------------------------------------------------------------------------------------
  //  Keyset Cursor Pagination
  //

  /**
   * @return Project[]
   */
  public function getProjectsKeyset(?string $flavor, string $max_version, int $limit, string $order_by, ?\DateTimeInterface $cursor_date = null, ?int $cursor_value = null, ?string $cursor_id = null, ?string $minor_id = null, ?string $tag = null, ?string $extension = null): array
  {
    $qb = $this->createQueryAllBuilder();
    $qb = $this->excludeUnavailableAndPrivateProjects($qb, $flavor, $max_version);
    $this->excludeNotForKidsOfOthers($qb, $minor_id);
    $this->filterByTagAndExtension($qb, $tag, $extension);

    $sort_field = match ($order_by) {
      'views' => 'e.views',
      'downloads' => 'e.downloads',
      default => 'e.uploaded_at',
    };

    $qb->orderBy($sort_field, \SortDirection::Descending)->addOrderBy('e.id', \SortDirection::Descending);
    $cursor_value_param = 'uploaded_at' === $order_by ? $cursor_date : $cursor_value;
    $this->applyKeysetCursor($qb, $sort_field, $cursor_value_param, $cursor_id);
    $qb->setMaxResults($limit);

    return $qb->getQuery()->getResult();
  }

  /**
   * @return Project[]
   */
  public function getFollowingProjectsKeyset(string $follower_id, ?string $flavor, string $max_version, int $limit, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null, ?string $minor_id = null): array
  {
    $qb = $this->createQueryAllBuilder();
    $qb = $this->excludeUnavailableAndPrivateProjects($qb, $flavor, $max_version);
    $this->excludeNotForKidsOfOthers($qb, $minor_id);

    $qb->innerJoin('u.followers', 'follower', Join::WITH, 'follower.id = :follower_id')
      ->andWhere('(u.enabled = true OR u.scratch_user_id IS NOT NULL)')
      ->andWhere('u.profile_hidden = false')
      ->andWhere('u.consent_status NOT IN (:blocked_consent)')
      ->setParameter('follower_id', $follower_id)
      ->setParameter('blocked_consent', \App\User\UserManager::BLOCKED_CONSENT)
      ->orderBy('e.uploaded_at', \SortDirection::Descending)
      ->addOrderBy('e.id', \SortDirection::Descending)
    ;
    $this->applyKeysetCursor($qb, 'e.uploaded_at', $cursor_date, $cursor_id);
    $qb->setMaxResults($limit);

    return $qb->getQuery()->getResult();
  }

  /**
   * Public projects the user reacted to, latest reaction first.
   *
   * @return array{projects: list<Project>, liked_at: array<string, \DateTimeInterface>} liked_at by project id
   */
  public function getLikedProjectsKeyset(string $user_id, ?string $flavor, string $max_version, int $limit, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null, ?string $minor_id = null, ?string $tag = null, ?string $extension = null): array
  {
    $qb = $this->createQueryAllBuilder();
    $qb = $this->excludeUnavailableAndPrivateProjects($qb, $flavor, $max_version);
    $this->excludeNotForKidsOfOthers($qb, $minor_id);
    $this->filterByTagAndExtension($qb, $tag, $extension);

    // One row per reaction type: only the latest one counts, or a project would fill several rows of a page.
    $newer_like = 'SELECT 1 FROM '.ProjectLike::class.' newer WHERE newer.project = l.project AND newer.user = l.user'
      .' AND (newer.created_at > l.created_at OR (newer.created_at = l.created_at AND newer.type > l.type))';

    $qb->addSelect('l.created_at AS liked_at')
      ->innerJoin(ProjectLike::class, 'l', Join::WITH, 'l.project = e AND l.user = :user_id')
      ->andWhere($qb->expr()->not($qb->expr()->exists($newer_like)))
      ->setParameter('user_id', $user_id)
      ->orderBy('l.created_at', \SortDirection::Descending)
      ->addOrderBy('e.id', \SortDirection::Descending)
    ;
    $this->applyKeysetCursor($qb, 'l.created_at', $cursor_date, $cursor_id);
    $qb->setMaxResults($limit);

    /** @var list<array{0: Project, liked_at: \DateTimeInterface}> $rows */
    $rows = $qb->getQuery()->getResult();

    $projects = [];
    $liked_at = [];
    foreach ($rows as $row) {
      $projects[] = $row[0];
      $liked_at[(string) $row[0]->getId()] = $row['liked_at'];
    }

    return ['projects' => $projects, 'liked_at' => $liked_at];
  }

  /**
   * Public projects whose code uses the brick and the browser player can run, most downloaded first.
   *
   * @return Project[]
   */
  public function getProjectsUsingBrickKeyset(string $brick_type, int $limit, ?int $cursor_downloads = null, ?string $cursor_id = null, ?string $minor_id = null): array
  {
    $qb = $this->createQueryAllBuilder();
    $qb = $this->excludeUnavailableAndPrivateProjects($qb);
    $qb->innerJoin(ProjectBrickUsage::class, 'bu', Join::WITH, 'bu.project = e')
      ->andWhere($qb->expr()->eq('bu.brick_type', ':brick_type'))
      ->andWhere($qb->expr()->eq('u.profile_hidden', $qb->expr()->literal(false)))
      // Examples play inline: only what the browser player runs
      ->andWhere($qb->expr()->gte('e.language_version', ':player_min_language_version'))
      ->setParameter('brick_type', $brick_type)
      ->setParameter('player_min_language_version', Project::PLAYER_MIN_LANGUAGE_VERSION)
    ;
    $this->excludeNotForKidsOfOthers($qb, $minor_id);
    $qb->orderBy('e.downloads', \SortDirection::Descending)->addOrderBy('e.id', \SortDirection::Descending);
    $this->applyKeysetCursor($qb, 'e.downloads', $cursor_downloads, $cursor_id);
    $qb->setMaxResults($limit);

    return $qb->getQuery()->getResult();
  }

  /**
   * @return Project[]
   */
  public function getPublicUserProjectsKeyset(string $user_id, ?string $flavor, string $max_version, int $limit, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null, bool $safe_for_kids_only = false): array
  {
    $qb = $this->createQueryAllBuilder();
    $qb = $this->excludeUnavailableAndPrivateProjects($qb, $flavor, $max_version);
    $qb->orderBy('e.uploaded_at', \SortDirection::Descending)->addOrderBy('e.id', \SortDirection::Descending);
    $qb->andWhere($qb->expr()->eq('e.user', ':user_id'))->setParameter('user_id', $user_id);
    if ($safe_for_kids_only) {
      $qb->andWhere($qb->expr()->eq('e.not_for_kids', 0));
    }
    $this->applyKeysetCursor($qb, 'e.uploaded_at', $cursor_date, $cursor_id);
    $qb->setMaxResults($limit);

    return $qb->getQuery()->getResult();
  }

  /**
   * @return Project[]
   */
  public function getUserProjectsKeyset(string $user_id, ?string $flavor, string $max_version, int $limit, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null, bool $safe_for_kids_only = false): array
  {
    $qb = $this->createQueryAllBuilder();
    // The owner's own list: their debug-build uploads are theirs to see, whichever client asks.
    $qb = $this->excludeUnavailableProjects($qb, $flavor, $max_version, 'e', true);
    $qb->orderBy('e.uploaded_at', \SortDirection::Descending)->addOrderBy('e.id', \SortDirection::Descending);
    $qb->andWhere($qb->expr()->eq('e.user', ':user_id'))->setParameter('user_id', $user_id);
    if ($safe_for_kids_only) {
      $qb->andWhere($qb->expr()->eq('e.not_for_kids', 0));
    }
    $this->applyKeysetCursor($qb, 'e.uploaded_at', $cursor_date, $cursor_id);
    $qb->setMaxResults($limit);

    return $qb->getQuery()->getResult();
  }

  /**
   * @return Project[]
   */
  public function getMoreProjectsFromUserKeyset(string $user_id, string $exclude_project_id, ?string $flavor, string $max_version, int $limit, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null, ?string $minor_id = null): array
  {
    $qb = $this->createQueryAllBuilder();
    $qb = $this->excludeUnavailableAndPrivateProjects($qb, $flavor, $max_version);
    $this->excludeNotForKidsOfOthers($qb, $minor_id);
    $qb->orderBy('e.uploaded_at', \SortDirection::Descending)->addOrderBy('e.id', \SortDirection::Descending);
    $qb->andWhere($qb->expr()->eq('e.user', ':user_id'))->setParameter('user_id', $user_id);
    $qb->andWhere($qb->expr()->neq('e.id', ':project_id'))->setParameter('project_id', $exclude_project_id);
    $this->applyKeysetCursor($qb, 'e.uploaded_at', $cursor_date, $cursor_id);
    $qb->setMaxResults($limit);

    return $qb->getQuery()->getResult();
  }

  /**
   * Projects ranked by shared extensions, tags, and brick types, excluding the source project and its author.
   *
   * @param list<string> $extra_excluded_project_ids
   *
   * @return array{projects: list<Project>, scores: array<string, int>}
   */
  public function findSimilarProjectsKeyset(
    string $source_project_id,
    ?string $exclude_user_id = null,
    ?string $flavor = null,
    string $max_version = '',
    int $limit = 20,
    ?int $cursor_score = null,
    ?int $cursor_downloads = null,
    ?string $cursor_id = null,
    ?string $minor_id = null,
    array $extra_excluded_project_ids = [],
    ?bool $is_debug_build_request = null,
  ): array {
    if ($limit <= 0) {
      return ['projects' => [], 'scores' => []];
    }

    $conn = $this->getEntityManager()->getConnection();
    $signals = $this->fetchProjectSimilaritySignals($conn, $source_project_id);

    $signal_branches = [];
    $params = [];
    $types = [];

    if ([] !== $signals['tag_ids']) {
      $signal_branches[] = 'SELECT pt.program_id AS project_id, '.self::SIMILAR_TAG_WEIGHT.' AS weight FROM program_tag pt WHERE pt.tag_id IN (:tag_ids)';
      $params['tag_ids'] = $signals['tag_ids'];
      $types['tag_ids'] = ArrayParameterType::INTEGER;
    }
    if ([] !== $signals['extension_ids']) {
      $signal_branches[] = 'SELECT pe.program_id AS project_id, '.self::SIMILAR_EXTENSION_WEIGHT.' AS weight FROM program_extension pe WHERE pe.extension_id IN (:extension_ids)';
      $params['extension_ids'] = $signals['extension_ids'];
      $types['extension_ids'] = ArrayParameterType::INTEGER;
    }
    if ([] !== $signals['brick_types']) {
      $signal_branches[] = 'SELECT pbu.project_id AS project_id, '.self::SIMILAR_BRICK_WEIGHT.' AS weight FROM project_brick_usage pbu WHERE pbu.brick_type IN (:brick_types)';
      $params['brick_types'] = $signals['brick_types'];
      $types['brick_types'] = ArrayParameterType::STRING;
    }

    if ([] === $signal_branches) {
      return ['projects' => [], 'scores' => []];
    }

    $excluded_ids = array_values(array_unique(array_filter([$source_project_id, ...$extra_excluded_project_ids])));
    $where = [
      'p.id NOT IN (:excluded_ids)',
      'p.visible = 1',
      'p.auto_hidden = 0',
      'p.private = 0',
      'p.has_missing_files = 0',
    ];
    $params['excluded_ids'] = $excluded_ids;
    $types['excluded_ids'] = ArrayParameterType::STRING;

    if (null !== $exclude_user_id && '' !== $exclude_user_id) {
      $where[] = 'p.user_id <> :exclude_user_id';
      $params['exclude_user_id'] = $exclude_user_id;
    }

    $include_debug = $is_debug_build_request ?? ($this->app_request->isDebugBuildRequest() || 'dev' === ($_ENV['APP_ENV'] ?? ''));
    if (!$include_debug) {
      $where[] = 'p.debug_build = 0';
    }

    $trimmed_flavor = trim((string) $flavor);
    if ('' !== $trimmed_flavor) {
      if ('!' === $trimmed_flavor[0]) {
        $excluded_flavor = substr($trimmed_flavor, 1);
        if ('' !== $excluded_flavor) {
          $where[] = 'p.flavor <> :excluded_flavor';
          $params['excluded_flavor'] = $excluded_flavor;
        }
      } else {
        $where[] = '(LOWER(p.flavor) LIKE :flavor_like OR EXISTS ('
          .'SELECT 1 FROM program_extension pe_f '
          .'INNER JOIN extension ext_f ON ext_f.id = pe_f.extension_id '
          .'WHERE pe_f.program_id = p.id AND LOWER(ext_f.internal_title) LIKE :flavor_like'
          .'))';
        $params['flavor_like'] = strtolower($trimmed_flavor);
      }
    }

    if ('' !== $max_version) {
      $where[] = 'p.language_version <= :max_version';
      $params['max_version'] = $max_version;
    }

    if (null !== $minor_id) {
      $where[] = '(p.not_for_kids = 0 OR p.user_id = :minor_id)';
      $params['minor_id'] = $minor_id;
    }

    $having = '';
    if (null !== $cursor_score && null !== $cursor_downloads && null !== $cursor_id) {
      $having = 'HAVING similarity_score < :cursor_score '
        .'OR (similarity_score = :cursor_score AND ('
        .'p.downloads < :cursor_downloads OR (p.downloads = :cursor_downloads AND p.id < :cursor_id)'
        .'))';
      $params['cursor_score'] = $cursor_score;
      $types['cursor_score'] = ParameterType::INTEGER;
      $params['cursor_downloads'] = $cursor_downloads;
      $types['cursor_downloads'] = ParameterType::INTEGER;
      $params['cursor_id'] = $cursor_id;
    }

    $params['limit'] = $limit;
    $types['limit'] = ParameterType::INTEGER;

    $sql = sprintf(
      'SELECT p.id, CAST(SUM(s.weight) AS SIGNED) AS similarity_score '
      .'FROM (%s) s '
      .'INNER JOIN program p ON p.id = s.project_id '
      .'WHERE %s '
      .'GROUP BY p.id, p.downloads '
      .'%s '
      .'ORDER BY similarity_score DESC, p.downloads DESC, p.id DESC '
      .'LIMIT :limit',
      implode(' UNION ALL ', $signal_branches),
      implode(' AND ', $where),
      $having,
    );

    $rows = $conn->fetchAllAssociative($sql, $params, $types);
    if ([] === $rows) {
      return ['projects' => [], 'scores' => []];
    }

    $scores = [];
    $ordered_ids = [];
    foreach ($rows as $row) {
      $id = (string) $row['id'];
      $ordered_ids[] = $id;
      $scores[$id] = (int) $row['similarity_score'];
    }

    return [
      'projects' => $this->hydrateProjectsInOrder($ordered_ids),
      'scores' => $scores,
    ];
  }

  /**
   * @return array{tag_ids: list<int>, extension_ids: list<int>, brick_types: list<string>}
   */
  private function fetchProjectSimilaritySignals(Connection $conn, string $project_id): array
  {
    $tag_ids = array_map(
      intval(...),
      $conn->fetchFirstColumn('SELECT tag_id FROM program_tag WHERE program_id = ?', [$project_id])
    );
    $extension_ids = array_map(
      intval(...),
      $conn->fetchFirstColumn('SELECT extension_id FROM program_extension WHERE program_id = ?', [$project_id])
    );
    $brick_types = array_map(
      strval(...),
      $conn->fetchFirstColumn('SELECT brick_type FROM project_brick_usage WHERE project_id = ?', [$project_id])
    );

    if (count($brick_types) > self::MAX_SIMILAR_BRICK_TYPES) {
      $brick_types = array_map(
        strval(...),
        $conn->fetchFirstColumn(
          'SELECT brick_type FROM project_brick_usage WHERE brick_type IN (:brick_types) '
          .'GROUP BY brick_type ORDER BY COUNT(*) ASC, brick_type ASC LIMIT '.self::MAX_SIMILAR_BRICK_TYPES,
          ['brick_types' => $brick_types],
          ['brick_types' => ArrayParameterType::STRING],
        )
      );
    }

    return [
      'tag_ids' => $tag_ids,
      'extension_ids' => $extension_ids,
      'brick_types' => $brick_types,
    ];
  }

  /**
   * @param list<string> $ordered_ids
   *
   * @return list<Project>
   */
  private function hydrateProjectsInOrder(array $ordered_ids): array
  {
    /** @var list<Project> $entities */
    $entities = $this->createQueryAllBuilder()
      ->andWhere('e.id IN (:ids)')
      ->setParameter('ids', $ordered_ids)
      ->getQuery()
      ->getResult()
    ;

    $by_id = [];
    foreach ($entities as $entity) {
      $id = $entity->getId();
      if (null !== $id) {
        $by_id[$id] = $entity;
      }
    }

    $ordered = [];
    foreach ($ordered_ids as $id) {
      if (isset($by_id[$id])) {
        $ordered[] = $by_id[$id];
      }
    }

    return $ordered;
  }

  /**
   * For a minor, leaves out other users' not-for-kids projects. In the query, so limit + 1 still sees
   * whether more rows exist.
   */
  private function excludeNotForKidsOfOthers(QueryBuilder $qb, ?string $minor_id): void
  {
    if (null === $minor_id) {
      return;
    }

    $qb->andWhere('e.not_for_kids = 0 OR e.user = :minor_id')
      ->setParameter('minor_id', $minor_id)
    ;
  }

  private function filterByTagAndExtension(QueryBuilder $qb, ?string $tag, ?string $extension): void
  {
    if (null !== $tag && '' !== $tag) {
      $qb->innerJoin('e.tags', 'tag_filter', Join::WITH, 'tag_filter.internal_title = :tag')
        ->setParameter('tag', $tag)
      ;
    }

    if (null !== $extension && '' !== $extension) {
      $qb->innerJoin('e.extensions', 'ext_filter', Join::WITH, 'ext_filter.internal_title = :filter_extension')
        ->setParameter('filter_extension', $extension)
      ;
    }
  }

  /**
   * Applies a keyset cursor WHERE clause for DESC ordering with id DESC tiebreaker.
   */
  private function applyKeysetCursor(QueryBuilder $qb, string $field, mixed $cursor_value, ?string $cursor_id): void
  {
    if (null === $cursor_value || null === $cursor_id) {
      return;
    }

    $qb->andWhere(
      sprintf('(%s < :cursor_value) OR (%s = :cursor_value AND e.id < :cursor_id)', $field, $field)
    )
      ->setParameter('cursor_value', $cursor_value)
      ->setParameter('cursor_id', $cursor_id)
    ;
  }

  // -------------------------------------------------------------------------------------------------------------------
  //  Remix System
  //

  /**
   * @param string[] $program_ids
   *
   * @return string[]
   *
   * @internal
   * ATTENTION! Internal use only! (no visible/private/debug check)
   */
  public function filterExistingProgramIds(array $program_ids): array
  {
    $query_builder = $this->createQueryBuilder('p');

    $result = $query_builder
      ->select(['p.id'])
      ->where('p.id IN (:program_ids)')
      ->setParameter('program_ids', $program_ids)
      ->distinct()
      ->getQuery()
      ->getResult()
    ;

    return array_map(static fn (array $data): mixed => $data['id'], $result);
  }

  /**
   * @param int[] $scratch_ids
   *
   * @return int[] those of the given Scratch ids that were already imported as a project
   */
  public function findImportedScratchIds(array $scratch_ids): array
  {
    if ([] === $scratch_ids) {
      return [];
    }

    $result = $this->createQueryBuilder('p')
      ->select('p.scratch_id')
      ->where('p.scratch_id IN (:scratch_ids)')
      ->setParameter('scratch_ids', $scratch_ids)
      ->getQuery()
      ->getSingleColumnResult()
    ;

    return array_map(intval(...), $result);
  }

  /**
   * Fetches project data without visibility filtering — used by the remix graph
   * which must show all connected projects regardless of visibility state.
   */
  public function getProjectDataByIdsUnfiltered(array $program_ids): array
  {
    if ([] === $program_ids) {
      return [];
    }

    return $this->createQueryBuilder('e')
      ->select(['e.id', 'e.name', 'e.uploaded_at', 'e.not_for_kids', 'u.username', 'u.id as ownerId', 'e.visible', 'e.auto_hidden', 'e.has_missing_files'])
      ->innerJoin('e.user', 'u')
      ->andWhere('e.id IN (:program_ids)')
      ->setParameter('program_ids', $program_ids)
      ->distinct()
      ->getQuery()
      ->getResult()
    ;
  }

  //
  // --------------------------------------------------------------------------------------------------------------------
  //
  private function createQueryAllBuilder(): QueryBuilder
  {
    return $this->createQueryBuilder('e')
      ->select('e')
      ->addSelect('u')
      ->leftJoin('e.user', 'u')
    ;
  }

  private function createQueryCountBuilder(): QueryBuilder
  {
    return $this->createQueryBuilder('e')->select(sprintf('count(%s.id)', 'e'));
  }

  private function getQueryCount(QueryBuilder $query_builder): int
  {
    try {
      return intval($query_builder->getQuery()->getSingleScalarResult());
    } catch (NonUniqueResultException|NoResultException) {
      return 0;
    }
  }

  private function setOrderBy(QueryBuilder $query_builder, string $order_by = '', string $order = 'DESC'): QueryBuilder
  {
    if ('' !== trim($order_by)) {
      $query_builder->orderBy('e.'.$order_by, 'ASC' === strtoupper($order) ? \SortDirection::Ascending : \SortDirection::Descending);
      // Add deterministic tiebreakers to ensure stable pagination
      // when multiple rows share the same primary sort value.
      $query_builder->addOrderBy('e.name', \SortDirection::Ascending);
      $query_builder->addOrderBy('e.id', \SortDirection::Ascending);
    }

    return $query_builder;
  }

  private function setPagination(QueryBuilder $query_builder, ?int $limit, ?int $offset): QueryBuilder
  {
    if (null !== $offset && $offset > 0) {
      $query_builder->setFirstResult($offset);
    }

    if (null !== $limit && $limit > 0) {
      $query_builder->setMaxResults($limit);
    }

    return $query_builder;
  }

  private function excludeUnavailableAndPrivateProjects(QueryBuilder $qb, ?string $flavor = null, string $max_version = '', ?bool $is_debug_build_request = null): QueryBuilder
  {
    $qb = $this->excludeUnavailableProjects($qb, $flavor, $max_version, 'e', $is_debug_build_request);
    $qb = $this->excludeProjectsWithMissingFiles($qb, 'e');

    return $this->excludePrivateProjects($qb, 'e');
  }

  private function excludeUnavailableProjects(QueryBuilder $qb, ?string $flavor = null, string $max_version = '', string $alias = 'e', ?bool $is_debug_build_request = null): QueryBuilder
  {
    $qb = $this->excludeInvisibleProjects($qb, $alias);
    $qb = $this->excludeDebugProjects($qb, $alias, $is_debug_build_request);
    $qb = $this->setFlavorConstraint($qb, $flavor, $alias);

    return $this->excludeProjectsWithTooHighLanguageVersion($qb, $max_version, $alias);
  }

  private function setFlavorConstraint(QueryBuilder $query_builder, ?string $flavor = null, string $alias = 'e'): QueryBuilder
  {
    if ('' === trim($flavor ?? '')) {
      return $query_builder;
    }

    if ('!' === $flavor[0]) {
      // Can be used when we explicitly want projects of other flavors (E.g to fill empty categories of a new flavor)
      return $query_builder
        ->andWhere($query_builder->expr()->neq($alias.'.flavor', ':flavor'))
        ->setParameter('flavor', substr($flavor, 1))
      ;
    }

    // Extensions are very similar to Flavors. (E.g. it does not care if a project has embroidery flavor or extension)
    // EXISTS instead of a join: a project with several extensions would fill several rows of a page.
    return $query_builder
      ->andWhere($query_builder->expr()->orX()->addMultiple([
        $query_builder->expr()->like('lower('.$alias.'.flavor)', ':flavor'),
        $query_builder->expr()->exists('SELECT 1 FROM '.Extension::class.' ext WHERE ext MEMBER OF '.$alias.'.extensions AND lower(ext.internal_title) LIKE :extension'),
      ]))
      ->setParameter('flavor', strtolower($flavor))
      ->setParameter('extension', strtolower($flavor))
    ;
  }

  private function excludeProjectsWithTooHighLanguageVersion(QueryBuilder $query_builder, string $max_version = '', string $alias = 'e'): QueryBuilder
  {
    if ('' !== $max_version) {
      $query_builder
        ->andWhere($query_builder->expr()->lte($alias.'.language_version', ':max_version'))
        ->setParameter('max_version', $max_version)
      ;
    }

    return $query_builder;
  }

  private function excludeDebugProjects(QueryBuilder $query_builder, string $alias = 'e', ?bool $is_debug_build_request = null): QueryBuilder
  {
    if (null === $is_debug_build_request) {
      if (!$this->app_request->isDebugBuildRequest() && 'dev' !== $_ENV['APP_ENV']) {
        $query_builder->andWhere(
          $query_builder->expr()->eq($alias.'.debug_build', $query_builder->expr()->literal(false))
        );
      }

      return $query_builder;
    }

    if (!$is_debug_build_request) {
      $query_builder->andWhere(
        $query_builder->expr()->eq($alias.'.debug_build', $query_builder->expr()->literal(false))
      );
    }

    return $query_builder;
  }

  private function excludeInvisibleProjects(QueryBuilder $query_builder, string $alias = 'e'): QueryBuilder
  {
    return $query_builder
      ->andWhere($query_builder->expr()->eq($alias.'.visible', $query_builder->expr()->literal(true)))
      ->andWhere($query_builder->expr()->eq($alias.'.auto_hidden', $query_builder->expr()->literal(false)))
    ;
  }

  /**
   * Projects whose files were lost stay out of public lists until their owner re-uploads them.
   * The owner's own list (excludeUnavailableProjects only) still shows them.
   */
  private function excludeProjectsWithMissingFiles(QueryBuilder $query_builder, string $alias = 'e'): QueryBuilder
  {
    return $query_builder->andWhere(
      $query_builder->expr()->eq($alias.'.has_missing_files', $query_builder->expr()->literal(false))
    );
  }

  private function excludePrivateProjects(QueryBuilder $query_builder, string $alias = 'e'): QueryBuilder
  {
    return $query_builder->andWhere(
      $query_builder->expr()->eq($alias.'.private', $query_builder->expr()->literal(false))
    );
  }

  private function excludeUnavailableAndPrivateProjectsElastica(BoolQuery $qb, ?string $flavor = null, string $max_version = ''): void
  {
    $this->excludePrivateProjectsElastica($qb);
    // must_not instead of must false: documents indexed before the field existed have no value
    $qb->addMustNot(new Query\Term(['has_missing_files' => true]));
    $this->excludeUnavailableProjectsElastica($qb, $flavor, $max_version);
  }

  private function excludeUnavailableProjectsElastica(BoolQuery $qb, ?string $flavor = null, string $max_version = ''): void
  {
    $this->excludeInvisibleProjectsElastica($qb);
    $this->excludeDebugProjectsElastica($qb);
    $this->setFlavorConstraintElastica($qb, $flavor);
    $this->excludeProjectsWithTooHighLanguageVersionElastica($qb, $max_version);
  }

  private function setFlavorConstraintElastica(BoolQuery $qb, ?string $flavor = null): void
  {
    $flavor = trim((string) $flavor);
    if ('' === $flavor) {
      return;
    }

    if ('!' === $flavor[0]) {
      $excluded = strtolower(substr($flavor, 1));
      if ('' !== $excluded) {
        $must_not = new BoolQuery();
        $must_not->addMustNot(new MatchQuery('flavor', $excluded));
        $qb->addMust($must_not);
      }

      return;
    }

    $should = new BoolQuery();
    $should->addShould(new Query\Wildcard('flavor', strtolower($flavor)));
    $should->addShould(new Query\Wildcard('getExtensionsString', strtolower($flavor)));

    $qb->addMust($should);
  }

  private function excludeProjectsWithTooHighLanguageVersionElastica(BoolQuery $qb, string $max_version = ''): void
  {
    if ('' !== $max_version) {
      $qb->addMust(new Query\Range('language_version', ['lte' => $max_version]));
    }
  }

  private function excludeDebugProjectsElastica(BoolQuery $qb): void
  {
    if ($this->app_request->isDebugBuildRequest()) {
      return;
    }
    if ('dev' === $_ENV['APP_ENV']) {
      return;
    }
    $qb->addMust(new Query\Term(['debug_build' => false]));
  }

  private function excludeInvisibleProjectsElastica(BoolQuery $qb): void
  {
    $qb->addMust(new Query\Term(['visible' => true]));
    $qb->addMust(new Query\Term(['auto_hidden' => false]));
  }

  private function excludePrivateProjectsElastica(BoolQuery $qb): void
  {
    $qb->addMust(new Query\Term(['private' => false]));
  }

  private function buildElasticaQuery(BoolQuery $bool_query, string $order_by, string $order): Query
  {
    $query = new Query();
    $query->setQuery($bool_query);
    if ('' !== $order_by) {
      $query->addSort([$order_by => $order]);
    }

    return $query;
  }

  public function findOneByName(string $programName): ?Project
  {
    return $this->findOneBy(['name' => $programName]);
  }

  /**
   * Get comment counts for multiple projects in a single query. Leaves out hidden and deleted comments, and the replies
   * to a hidden comment: they can't be opened either. A deleted comment stays listed as a placeholder with its replies.
   *
   * @param string[] $project_ids
   *
   * @return array<string, int> map of project_id => comment count
   */
  public function getCommentCountsForProjects(array $project_ids): array
  {
    if ([] === $project_ids) {
      return [];
    }

    $em = $this->getEntityManager();
    $qb = $em->createQueryBuilder();

    /** @var array<array{project_id: string, cnt: string}> $results */
    $results = $qb
      ->select('IDENTITY(c.project) AS project_id, COUNT(c) AS cnt')
      ->from(UserComment::class, 'c')
      ->leftJoin(UserComment::class, 'parent', Join::WITH, 'parent.id = c.parent_id')
      ->where($qb->expr()->in('c.project', ':ids'))
      ->andWhere('c.auto_hidden = false')
      ->andWhere('c.is_deleted = false')
      ->andWhere('c.parent_id IS NULL OR parent.auto_hidden = false')
      ->setParameter('ids', $project_ids)
      ->groupBy('c.project')
      ->getQuery()
      ->getResult()
    ;

    $counts = [];
    foreach ($results as $row) {
      $counts[(string) $row['project_id']] = (int) $row['cnt'];
    }

    return $counts;
  }
}
