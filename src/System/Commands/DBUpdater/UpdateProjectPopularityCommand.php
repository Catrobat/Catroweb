<?php

declare(strict_types=1);

namespace App\System\Commands\DBUpdater;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\ProjectLike;
use App\DB\Entity\Project\Remix\ProjectRemixRelation;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'catrobat:update:popularity', description: 'Updating the popularity score of projects')]
class UpdateProjectPopularityCommand extends Command
{
  final public const int BATCH_SIZE = 1000;

  // Weights for the popularity score computation
  final public const int VIEWS_W = 10;

  final public const int DOWNLOADS_W = 30;

  final public const int REMIXES_W = 45;

  final public const int REACTIONS_W = 15;

  /**
   * @param int<1, max> $batch_size
   */
  public function __construct(
    protected EntityManagerInterface $entity_manager,
    #[Autowire(service: 'fos_elastica.object_persister.app_program')]
    private readonly ObjectPersisterInterface $program_persister,
    private readonly int $batch_size = self::BATCH_SIZE,
  ) {
    parent::__construct();
  }

  // Compute and update popularity score for every project
  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $min_max_values = $this->getMinMaxValues();
    $changed_ids = [];
    $last_id = '';
    try {
      // Paging by id keeps the pages stable while projects are added, removed or updated.
      while ([] !== $projects = $this->fetchProjectsAfter($last_id)) {
        $ids = array_column($projects, 'id');
        $remixes = $this->countByProject(ProjectRemixRelation::class, 'ancestor_id', $ids);
        $reactions = $this->countByProject(ProjectLike::class, 'program_id', $ids);

        $scores = [];
        foreach ($projects as $project) {
          $id = $project['id'];
          $popularity = $this->computePopularity($project['views'], $project['downloads'], $remixes[$id] ?? 0, $reactions[$id] ?? 0, $min_max_values);
          if ($popularity !== round($project['popularity'], 2)) {
            $scores[$id] = $popularity;
          }
        }

        $this->writeScores($scores);
        array_push($changed_ids, ...array_map(strval(...), array_keys($scores)));
        $last_id = $ids[count($ids) - 1];
      }
    } finally {
      // Save every score before indexing, so an index outage cannot leave later pages stale.
      // Saved scores are indexed even if a later page failed: the next run would see them as unchanged and skip them.
      foreach (array_chunk($changed_ids, $this->batch_size) as $ids) {
        $this->entity_manager->clear();
        $this->program_persister->replaceMany($this->entity_manager->getRepository(Project::class)->findBy(['id' => $ids]));
      }
    }

    $output->writeln('Popularity scores have been updated');

    return Command::SUCCESS;
  }

  /**
   * @return array<array{id: string, views: int, downloads: int, popularity: float}>
   */
  private function fetchProjectsAfter(string $last_id): array
  {
    return $this->entity_manager->createQueryBuilder()
      ->select('p.id', 'p.views', 'p.downloads', 'p.popularity')
      ->from(Project::class, 'p')
      ->where('p.id > :last_id')
      ->setParameter('last_id', $last_id)
      ->orderBy('p.id', \SortDirection::Ascending)
      ->setMaxResults($this->batch_size)
      ->getQuery()
      ->getArrayResult()
    ;
  }

  /**
   * @param class-string $entity
   * @param list<string> $ids
   *
   * @return array<string, int> project id => number of rows, only projects with at least one
   */
  private function countByProject(string $entity, string $id_field, array $ids): array
  {
    $rows = $this->entity_manager->createQueryBuilder()
      ->select("e.{$id_field} AS id", "COUNT(e.{$id_field}) AS total")
      ->from($entity, 'e')
      ->where("e.{$id_field} IN (:ids)")
      ->setParameter('ids', $ids)
      ->groupBy("e.{$id_field}")
      ->getQuery()
      ->getArrayResult()
    ;

    return array_map(intval(...), array_column($rows, 'total', 'id'));
  }

  /**
   * Bypasses the entity on purpose: its PreUpdate hook would mark the projects as modified.
   *
   * @param array<string, float> $scores project id => score
   */
  private function writeScores(array $scores): void
  {
    if ([] === $scores) {
      return;
    }

    $case_params = [];
    foreach ($scores as $id => $score) {
      $case_params[] = (string) $id; // numeric ids became int keys
      $case_params[] = $score;
    }

    $this->entity_manager->getConnection()->executeStatement(
      sprintf(
        'UPDATE %s SET popularity = CASE id%s END WHERE id IN (%s)',
        $this->entity_manager->getClassMetadata(Project::class)->getTableName(),
        str_repeat(' WHEN ? THEN ?', count($scores)),
        implode(',', array_fill(0, count($scores), '?'))
      ),
      [...$case_params, ...array_map(strval(...), array_keys($scores))]
    );
  }

  protected function computePopularity(int $views, int $downloads, int $remixes, int $reactions, array $min_max_values): float
  {
    return round(
      $this->scale($views, $min_max_values['views_min'], $min_max_values['views_max']) * self::VIEWS_W
      + $this->scale($downloads, $min_max_values['downloads_min'], $min_max_values['downloads_max']) * self::DOWNLOADS_W
      + $this->scale($remixes, $min_max_values['remixes_min'], $min_max_values['remixes_max']) * self::REMIXES_W
      + $this->scale($reactions, $min_max_values['reactions_min'], $min_max_values['reactions_max']) * self::REACTIONS_W,
      2
    );
  }

  // Scale the data into a range between 0 and 1
  // Currently just min max scaling
  protected function scale(int $x, int $min, int $max): float
  {
    if (0 === $max - $min) {
      return 0;
    }

    return ($x - $min) / ($max - $min);
  }

  // Get minimum and maximum values of all categories relevant for pupularity score
  protected function getMinMaxValues(): array
  {
    return $this->getMinMaxViews() + $this->getMinMaxDownloads() + $this->getMinMaxRemixes() + $this->getMinMaxReactions();
  }

  // Get minimum and maximum values of project views
  protected function getMinMaxViews(): array
  {
    $query_builder = $this->entity_manager->getRepository(Project::class)->createQueryBuilder('e');
    $query_builder->select($query_builder->expr()->min('e.views'));

    $min = $query_builder->getQuery()->getResult()[0][1];
    $query_builder->select($query_builder->expr()->max('e.views'));
    $max = $query_builder->getQuery()->getResult()[0][1];

    return [
      'views_min' => $min,
      'views_max' => $max,
    ];
  }

  // Get minimum and maximum values of project downloads
  protected function getMinMaxDownloads(): array
  {
    $query_builder = $this->entity_manager->getRepository(Project::class)->createQueryBuilder('e');
    $query_builder->select($query_builder->expr()->min('e.downloads'));

    $min = $query_builder->getQuery()->getResult()[0][1];
    $query_builder->select($query_builder->expr()->max('e.downloads'));
    $max = $query_builder->getQuery()->getResult()[0][1];

    return [
      'downloads_min' => $min,
      'downloads_max' => $max,
    ];
  }

  // Get minimum and maximum values of project remixes
  protected function getMinMaxRemixes(): array
  {
    $query_builder = $this->entity_manager->createQueryBuilder();
    $query_builder
      ->select('COUNT(r.ancestor_id) as count')
      ->from(Project::class, 'p')
      ->leftJoin(ProjectRemixRelation::class, 'r', Join::ON, 'p.id = r.ancestor_id')
      ->groupBy('r.ancestor_id')
      ->orderBy('count', \SortDirection::Descending)
    ;
    $max = $query_builder->getQuery()->getResult()[0]['count'];
    $query_builder->orderBy('count', \SortDirection::Ascending);
    $min = $query_builder->getQuery()->getResult()[0]['count'];

    return [
      'remixes_min' => $min,
      'remixes_max' => $max,
    ];
  }

  // Get minimum and maximum values of project reactions
  protected function getMinMaxReactions(): array
  {
    $query_builder = $this->entity_manager->createQueryBuilder();

    $query_builder
      ->select('COUNT(e.program_id) as count')
      ->from(Project::class, 'p')
      ->leftJoin(ProjectLike::class, 'e', Join::ON, 'p.id = e.program_id')
      ->groupBy('e.program_id')
      ->orderBy('count', \SortDirection::Descending)
      ->setMaxResults(1)
    ;

    $max = $query_builder->getQuery()->getResult()[0]['count'];
    $query_builder->orderBy('count', \SortDirection::Ascending);
    $min = $query_builder->getQuery()->getResult()[0]['count'];

    return [
      'reactions_min' => $min,
      'reactions_max' => $max,
    ];
  }
}
