<?php

declare(strict_types=1);

namespace App\User;

use App\DB\Entity\Project\Project;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The FOS Elastica listener only re-indexes a project when the project itself changes, so after a rename the search
 * would keep finding the projects under the old username. Walks the projects by id, one batch at a time; a retried
 * job simply indexes them again.
 */
#[AsMessageHandler]
final readonly class ReindexUserProjectsHandler
{
  public const int BATCH = 100;

  public function __construct(
    private EntityManagerInterface $entity_manager,
    #[Autowire(service: 'fos_elastica.object_persister.app_program')]
    private ObjectPersisterInterface $program_persister,
  ) {
  }

  public function __invoke(ReindexUserProjects $message): void
  {
    $after = '';
    do {
      /** @var list<string> $ids */
      $ids = $this->entity_manager->createQuery(
        'SELECT p.id FROM '.Project::class.' p WHERE IDENTITY(p.user) = :user AND p.id > :after ORDER BY p.id'
      )->setParameter('user', $message->user_id)->setParameter('after', $after)->setMaxResults(self::BATCH)->getSingleColumnResult();

      if ([] === $ids) {
        return;
      }

      // Not clear(), and no detaching of what was managed before: with the sync transport (tests) this runs inside
      // the request, whose entities (and the collections that reference them) must stay managed.
      $unit_of_work = $this->entity_manager->getUnitOfWork();
      $loaded_before = array_filter($ids, static fn (string $id): bool => false !== $unit_of_work->tryGetById($id, Project::class));

      $projects = $this->entity_manager->getRepository(Project::class)->findBy(['id' => $ids]);
      $this->program_persister->replaceMany($projects);

      foreach ($projects as $project) {
        if (!in_array((string) $project->getId(), $loaded_before, true)) {
          $this->entity_manager->detach($project);
        }
      }

      $after = (string) end($ids);
    } while (self::BATCH === count($ids));
  }
}
