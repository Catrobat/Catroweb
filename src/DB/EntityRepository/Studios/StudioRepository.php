<?php

declare(strict_types=1);

namespace App\DB\EntityRepository\Studios;

use App\DB\Entity\Studio\Studio;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Studio>
 */
class StudioRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $managerRegistry)
  {
    parent::__construct($managerRegistry, Studio::class);
  }

  public function findStudioById(string $id): ?Studio
  {
    return $this->findOneBy(['id' => $id]);
  }

  public function findStudioByName(string $name): ?Studio
  {
    return $this->findOneBy(['name' => $name]);
  }
}
