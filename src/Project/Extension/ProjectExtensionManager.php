<?php

declare(strict_types=1);

namespace App\Project\Extension;

use App\DB\Entity\Project\Extension;
use App\DB\Entity\Project\Project;
use App\DB\EntityRepository\Project\ExtensionRepository;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

class ProjectExtensionManager
{
  public function __construct(
    protected ExtensionRepository $extension_repository,
    protected LoggerInterface $logger,
    protected EntityManagerInterface $entity_manager,
  ) {
  }

  public function addExtensions(ExtractedCatrobatFile $extracted_file, Project $project, bool $flush = true): void
  {
    $project->removeAllExtensions();

    $code_xml = strval($extracted_file->getProjectXmlProperties()->asXML());

    // What about drone, raspberry, chromecast ?
    $this->addArduinoExtensions($project, $code_xml);
    $this->addPhiroExtensions($project, $code_xml);
    $this->addEmbroideryExtensions($project, $code_xml);
    $this->addMindstormsExtensions($project, $code_xml);
    $this->addMultiplayerExtensions($project, $code_xml);

    $this->saveProject($project, $flush);
  }

  /**
   * @throws \Exception
   */
  public function addMultiplayerExtensions(Project $project, string $code_xml): void
  {
    if ($this->isMultiplayerProject($code_xml)) {
      $extension = $this->getExtension(Extension::MULTIPLAYER);
      if (!is_null($extension)) {
        $project->addExtension($extension);
      }
    }
  }

  /**
   * @throws \Exception
   */
  public function addArduinoExtensions(Project $project, string $code_xml): void
  {
    if ($this->isAnArduinoProject($code_xml)) {
      $extension = $this->getExtension(Extension::ARDUINO);
      if (!is_null($extension)) {
        $project->addExtension($extension);
      }
    }
  }

  /**
   * @throws \Exception
   */
  public function addEmbroideryExtensions(Project $project, string $code_xml): void
  {
    if ($this->isAnEmbroideryProject($code_xml)) {
      $extension = $this->getExtension(Extension::EMBROIDERY);
      if (!is_null($extension)) {
        $project->addExtension($extension);
      }
    }
  }

  /**
   * @throws \Exception
   */
  public function addMindstormsExtensions(Project $project, string $code_xml): void
  {
    if ($this->isAMindstormsProject($code_xml)) {
      $extension = $this->getExtension(Extension::MINDSTORMS);
      if (!is_null($extension)) {
        $project->addExtension($extension);
      }
    }
  }

  /**
   * @throws \Exception
   */
  public function addPhiroExtensions(Project $project, string $code_xml): void
  {
    if ($this->isAPhiroProject($code_xml)) {
      $extension = $this->getExtension(Extension::PHIRO);
      if (!is_null($extension)) {
        $project->addExtension($extension);
      }
    }
  }

  public function isAnArduinoProject(string $code_xml): bool
  {
    return str_contains($code_xml, '<brick type="Arduino');
  }

  public function isMultiplayerProject(string $code_xml): bool
  {
    return str_contains($code_xml, '<programMultiplayerVariableList>') && str_contains($code_xml, '</programMultiplayerVariableList>');
  }

  public function isAnEmbroideryProject(string $code_xml): bool
  {
    // Any embroidery brick, not only the single stitch (same list as CodeStatisticsParser)
    return 1 === preg_match('/<brick type="(Stitch|RunningStitch|StopRunningStitch|ZigZagStitch|TripleStitch|SewUp|SetThreadColor|WriteEmbroideryToFile)Brick"/', $code_xml);
  }

  public function isAMindstormsProject(string $code_xml): bool
  {
    return 1 === preg_match('/\"legonxt|\"legoev3/i', $code_xml);
  }

  public function isAPhiroProject(string $code_xml): bool
  {
    return str_contains($code_xml, '<brick type="Phiro');
  }

  /**
   * @throws \Exception
   */
  protected function getExtension(string $internal_title): ?Extension
  {
    /** @var Extension|null $extension */
    $extension = $this->extension_repository->findOneBy(['internal_title' => $internal_title]);
    if (null === $extension) {
      $this->logger->alert(sprintf('Extension `%s` is missing!', $internal_title));
    }

    return $extension;
  }

  protected function saveProject(Project $project, bool $flush = true): void
  {
    $this->entity_manager->persist($project);
    if ($flush) {
      $this->entity_manager->flush();
    }
  }
}
