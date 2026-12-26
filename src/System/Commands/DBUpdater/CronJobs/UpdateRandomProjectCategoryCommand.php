<?php

declare(strict_types=1);

namespace App\System\Commands\DBUpdater\CronJobs;

use App\DB\Entity\Project\Project;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'catrobat:workflow:update_random_project_category', description: "Update random projects' category.")]
class UpdateRandomProjectCategoryCommand extends Command
{
  protected const int LIMIT = 100;

  public function __construct(
    protected EntityManagerInterface $entity_manager,
    #[Autowire(service: 'fos_elastica.object_persister.app_program')]
    private readonly ObjectPersisterInterface $program_persister,
  ) {
    parent::__construct();
  }

  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $previous_ids = $this->entity_manager->createQueryBuilder()
      ->select('p.id')
      ->from(Project::class, 'p')
      ->where('p.rand <> 0')
      ->getQuery()
      ->getSingleColumnResult()
    ;
    // Only projects that public lists show: the lists drop the others, and fill up with the rest by name.
    $random_ids = $this->entity_manager->createQueryBuilder()
      ->select('p.id')
      ->from(Project::class, 'p')
      ->where('p.visible = true')
      ->andWhere('p.auto_hidden = false')
      ->andWhere('p.private = false')
      ->andWhere('p.has_missing_files = false')
      ->andWhere('p.debug_build = false')
      ->setMaxResults(self::LIMIT)
      ->orderBy('RAND()', \SortDirection::Descending)
      ->getQuery()
      ->getSingleColumnResult()
    ;

    // DQL updates bypass the PreUpdate hook, which would mark the projects as modified.
    // One transaction, so a failed run keeps the old category and the next run still knows which projects to re-index.
    $this->entity_manager->wrapInTransaction(static function (EntityManagerInterface $entity_manager) use ($random_ids): void {
      $entity_manager->createQueryBuilder()
        ->update(Project::class, 'p')
        ->set('p.rand', 0)
        ->where('p.rand <> 0')
        ->getQuery()
        ->execute()
      ;
      foreach ($random_ids as $index => $id) {
        $entity_manager->createQueryBuilder()
          ->update(Project::class, 'p')
          ->set('p.rand', ':rand')
          ->where('p.id = :id')
          ->setParameter('rand', $index + 1)
          ->setParameter('id', $id)
          ->getQuery()
          ->execute()
        ;
      }
    });

    // They also bypass the FOS Elastica listeners, so projects that left the category are re-indexed too.
    $changed_ids = array_values(array_unique([...$previous_ids, ...$random_ids]));
    if ([] !== $changed_ids) {
      $this->entity_manager->clear();
      $this->program_persister->replaceMany($this->entity_manager->getRepository(Project::class)->findBy(['id' => $changed_ids]));
    }

    return Command::SUCCESS;
  }
}
