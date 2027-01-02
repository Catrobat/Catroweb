<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Moderation;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Moderation\ContentModerationActionRepository;
use App\DB\EntityRepository\Moderation\ContentReportRepository;
use App\Moderation\TrustScoreCalculator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * @internal
 */
#[CoversClass(TrustScoreCalculator::class)]
final class TrustScoreActivityTest extends KernelTestCase
{
  /**
   * @param \Closure(Project, UserComment): mixed $change what happens to the user's second project and comment
   */
  #[DataProvider('provideContentChanges')]
  public function testActivityScoreCountsOnlyContentThatIsStillThere(float $expected_score, \Closure $change): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $connection = $em->getConnection();
    $connection->beginTransaction();

    try {
      // A new, unverified account without reports: only the activity counts.
      $username = 'trust-activity-'.bin2hex(random_bytes(6));
      $user = new User();
      $user->setUsername($username);
      $user->setEmail($username.'@localhost.org');
      $user->setPassword('hash');
      $user->changeCreatedAt(new \DateTime());
      $em->persist($user);

      $this->addProjectWithComment($em, $user, $username.'-1');
      [$project, $comment] = $this->addProjectWithComment($em, $user, $username.'-2');
      $change($project, $comment);
      $em->flush();

      $report_repository = $this->createStub(ContentReportRepository::class);
      $report_repository->method('getWeightedReportAccuracy')->willReturn(['accepted' => 0.0, 'rejected' => 0.0]);
      $calculator = new TrustScoreCalculator(
        $report_repository,
        new ArrayAdapter(),
        $this->createStub(ContentModerationActionRepository::class),
        $em,
      );

      $this->assertEqualsWithDelta($expected_score, $calculator->calculate($user), 0.001);
    } finally {
      $connection->rollBack();
      $em->clear();
    }
  }

  /**
   * A project is worth 0.3 and a comment 0.05.
   *
   * @return \Generator<string, array{float, \Closure(Project, UserComment): mixed}>
   */
  public static function provideContentChanges(): \Generator
  {
    yield 'nothing removed' => [0.7, static fn (): null => null];
    yield 'private project' => [0.7, static fn (Project $project): Project => $project->setPrivate(true)];
    yield 'deleted project' => [0.4, static fn (Project $project): Project => $project->setVisible(false)];
    yield 'hidden project' => [0.4, static fn (Project $project): Project => $project->setAutoHidden(true)];
    yield 'deleted comment' => [0.65, static fn (Project $project, UserComment $comment): UserComment => $comment->setIsDeleted(true)];
    yield 'hidden comment' => [0.65, static fn (Project $project, UserComment $comment): UserComment => $comment->setAutoHidden(true)];
  }

  /**
   * @return array{Project, UserComment}
   */
  private function addProjectWithComment(EntityManagerInterface $em, User $user, string $name): array
  {
    $project = new Project();
    $project->setUser($user);
    $project->setName($name);
    $project->setCatrobatVersionName('1.0');
    $project->setLanguageVersion('0.99');
    $project->setUploadIp('127.0.0.1');
    $project->setFilesize(1);
    $project->setUploadLanguage('en');
    $project->setUploadedAt(new \DateTime());
    $em->persist($project);

    $comment = new UserComment();
    $comment->setUser($user);
    $comment->setUsername((string) $user->getUsername());
    $comment->setText('text');
    $comment->setProject($project);
    $comment->setUploadDate(new \DateTime());
    $em->persist($comment);

    return [$project, $comment];
  }
}
