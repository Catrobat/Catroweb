<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Storage;

use App\DB\Entity\Moderation\ContentAppeal;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\DB\Enum\AppealState;
use App\DB\Enum\ContentType;
use App\Storage\StorageLifecycleService;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An expired project must not be deleted while a moderator still has to decide about its owner's appeal.
 *
 * @internal
 */
#[CoversClass(StorageLifecycleService::class)]
final class AppealedProjectRetentionTest extends KernelTestCase
{
  public function testKeepsAnExpiredProjectUntilItsAppealIsDecided(): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $storage = self::getContainer()->get(StorageLifecycleService::class);
    $this->assertInstanceOf(StorageLifecycleService::class, $storage);

    $owner = $this->user();
    $appealed = $this->expiredProject($owner);
    $not_appealed = $this->expiredProject($owner);
    $appeal = $this->appeal($owner, ContentType::Project, $appealed);
    $banned = $this->user();
    $of_banned = $this->expiredProject($banned);
    $this->appeal($banned, ContentType::User, (string) $banned->getId());
    $em->flush();
    $appeal_id = $appeal->getId();
    $em->clear();

    $storage->deleteExpiredProjects();

    $this->assertNotNull($em->find(Project::class, $appealed), 'the hide is appealed');
    $this->assertNotNull($em->find(Project::class, $of_banned), 'the ban of the owner is appealed');
    $this->assertNull($em->find(Project::class, $not_appealed));

    $em->find(ContentAppeal::class, $appeal_id)?->setState(AppealState::Rejected->value);
    $em->flush();
    $em->clear();

    $storage->deleteExpiredProjects();

    $this->assertNull($em->find(Project::class, $appealed), 'the appeal was rejected');
  }

  private function user(): User
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);

    return $users->insertUser(['name' => 'appeal'.bin2hex(random_bytes(6))]);
  }

  /** Not visible: expires at once in every tier rule, without a warning period. */
  private function expiredProject(User $owner): string
  {
    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);
    $project = $projects->insertProject(['name' => 'appealed', 'owned by' => $owner->getUsername()]);
    $project->setUploadedAt(new \DateTime('-2 days'));
    $project->setAutoHidden(true);
    $project->setVisible(false);

    return (string) $project->getId();
  }

  private function appeal(User $owner, ContentType $type, string $content_id): ContentAppeal
  {
    $appeal = new ContentAppeal()
      ->setContentType($type->value)
      ->setContentId($content_id)
      ->setAppellant($owner)
      ->setReason('please look again')
    ;
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $em->persist($appeal);

    return $appeal;
  }
}
