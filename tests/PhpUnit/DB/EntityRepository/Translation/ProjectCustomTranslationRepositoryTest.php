<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\Translation;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Translation\ProjectCustomTranslation;
use App\DB\EntityRepository\Translation\ProjectCustomTranslationRepository;
use App\Storage\StorageLifecycleService;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(ProjectCustomTranslationRepository::class)]
final class ProjectCustomTranslationRepositoryTest extends KernelTestCase
{
  private EntityManagerInterface $em;

  private ProjectCustomTranslationRepository $repository;

  private Project $project;

  #[\Override]
  protected function setUp(): void
  {
    self::bootKernel();
    $container = self::getContainer();

    $em = $container->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $this->em = $em;

    $repository = $container->get(ProjectCustomTranslationRepository::class);
    $this->assertInstanceOf(ProjectCustomTranslationRepository::class, $repository);
    $this->repository = $repository;

    $users = $container->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $owner = $users->insertUser(['name' => 'translator'.uniqid()]);

    $projects = $container->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);
    $this->project = $projects->insertProject(['name' => 'custom translation '.uniqid(), 'owned by' => $owner->getUsername()]);
  }

  #[\Override]
  protected function tearDown(): void
  {
    $this->em->clear();
    $project = $this->em->find(Project::class, $this->project->getId());
    if ($project instanceof Project) {
      $storage = self::getContainer()->get(StorageLifecycleService::class);
      $this->assertInstanceOf(StorageLifecycleService::class, $storage);
      $storage->hardDeleteProject($project);
    }

    parent::tearDown();
  }

  public function testTheFieldsOfALanguageShareOneRow(): void
  {
    $this->repository->addNameTranslation($this->project, 'fr', 'nom');
    $this->repository->addDescriptionTranslation($this->project, 'fr', 'description');
    $this->repository->addCreditTranslation($this->project, 'fr', 'crédits');
    $this->em->clear();

    $this->assertSame(['fr'], $this->repository->listDefinedLanguages($this->project));
    $this->assertSame('nom', $this->repository->getNameTranslation($this->project, 'fr'));
    $this->assertSame('description', $this->repository->getDescriptionTranslation($this->project, 'fr'));
    $this->assertSame('crédits', $this->repository->getCreditTranslation($this->project, 'fr'));
  }

  public function testSavingTheSameTextAgainKeepsOneRow(): void
  {
    // The update changes nothing, so this takes the path of a request whose row a parallel request added first.
    $this->assertTrue($this->repository->addNameTranslation($this->project, 'fr', 'nom'));
    $this->assertTrue($this->repository->addNameTranslation($this->project, 'fr', 'nom'));
    $this->assertTrue($this->repository->addDescriptionTranslation($this->project, 'fr', 'description'));
    $this->em->clear();

    $this->assertSame(['fr'], $this->repository->listDefinedLanguages($this->project));
    $this->assertSame('nom', $this->repository->getNameTranslation($this->project, 'fr'));
    $this->assertSame('description', $this->repository->getDescriptionTranslation($this->project, 'fr'));
  }

  public function testALanguageCannotGetASecondRow(): void
  {
    $this->repository->addNameTranslation($this->project, 'fr', 'nom');

    $metadata = $this->em->getClassMetadata(ProjectCustomTranslation::class);
    $this->expectException(UniqueConstraintViolationException::class);
    $this->em->getConnection()->insert($metadata->getTableName(), [
      $metadata->getSingleAssociationJoinColumnName('project') => $this->project->getId(),
      $metadata->getColumnName('language') => 'fr',
      $metadata->getColumnName('description') => 'description',
    ]);
  }
}
