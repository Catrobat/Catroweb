<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Moderation;

use App\DB\Entity\Moderation\ContentModerationAction;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Moderation\ContentModerationActionRepository;
use App\DB\Enum\ContentType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(ContentModerationActionRepository::class)]
final class ContentModerationActionRepositoryTest extends KernelTestCase
{
  /**
   * @param list<string> $actions
   */
  #[DataProvider('provideActions')]
  public function testIsHiddenByAdmin(bool $expected, ContentType $content_type, array $actions): void
  {
    $content_id = 'audit '.uniqid();
    $repository = $this->createRepositoryWithActions($content_type, $content_id, $actions);

    $this->assertSame($expected, $repository->isHiddenByAdmin($content_type->value, $content_id));
  }

  /**
   * @return \Generator<string, array{bool, ContentType, list<string>}>
   */
  public static function provideActions(): \Generator
  {
    $auto_hidden = ContentModerationAction::ACTION_AUTO_HIDDEN;
    $warned = ContentModerationAction::ACTION_ADMIN_WARNED;
    $accepted = ContentModerationAction::ACTION_ADMIN_CONFIRMED;
    $hide_warned = ContentModerationAction::ACTION_ADMIN_HIDE_WARNED;
    $banned = ContentModerationAction::ACTION_ADMIN_BANNED;
    $reversed = ContentModerationAction::ACTION_ADMIN_REVERSED;
    $appeal_approved = ContentModerationAction::ACTION_APPEAL_APPROVED;
    $report_rejected = ContentModerationAction::ACTION_REPORT_REJECTED;

    yield 'project without a row' => [false, ContentType::Project, []];
    yield 'project hidden by the community' => [false, ContentType::Project, [$auto_hidden]];
    yield 'project warned, then hidden by the community' => [false, ContentType::Project, [$warned, $auto_hidden]];
    yield 'project report accepted' => [true, ContentType::Project, [$auto_hidden, $accepted]];
    yield 'project hidden with a warning' => [true, ContentType::Project, [$hide_warned]];
    yield 'project hidden by an admin, flagged by a late image scan' => [true, ContentType::Project, [$hide_warned, $auto_hidden]];
    yield 'project restored, then hidden by the community' => [false, ContentType::Project, [$accepted, $appeal_approved, $auto_hidden]];

    yield 'account hidden by the community' => [false, ContentType::User, [$auto_hidden]];
    yield 'account banned' => [true, ContentType::User, [$banned]];
    yield 'account hidden by the community, then banned' => [true, ContentType::User, [$auto_hidden, $banned]];
    yield 'account hidden by the community again after a lifted ban' => [false, ContentType::User, [$banned, $reversed, $auto_hidden]];
    yield 'account banned, later report rejected' => [true, ContentType::User, [$banned, $report_rejected]];
    yield 'account banned with raw SQL' => [true, ContentType::User, []];
    yield 'account banned again with raw SQL' => [true, ContentType::User, [$banned, $reversed]];
  }

  /**
   * @param list<string> $actions
   */
  private function createRepositoryWithActions(ContentType $content_type, string $content_id, array $actions): ContentModerationActionRepository
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $this->addActions($em, $content_type, $content_id, $actions);

    $repository = $em->getRepository(ContentModerationAction::class);
    $this->assertInstanceOf(ContentModerationActionRepository::class, $repository);

    return $repository;
  }

  /**
   * @param list<string> $actions
   */
  private function addActions(EntityManagerInterface $em, ContentType $content_type, string $content_id, array $actions): void
  {
    foreach ($actions as $action) {
      $audit = new ContentModerationAction();
      $audit->setContentType($content_type->value);
      $audit->setContentId($content_id);
      $audit->setAction($action);
      // Not the PrePersist default: other test files leave TimeUtils frozen in the past, outside the counted days.
      $audit->setCreatedAt(new \DateTime());
      $em->persist($audit);
      $em->flush();
    }
  }

  /**
   * @param list<string> $actions
   */
  #[DataProvider('provideActionsOfAcceptedReports')]
  public function testIsReportedHideLifted(bool $expected, array $actions): void
  {
    $content_id = 'audit '.uniqid();
    $repository = $this->createRepositoryWithActions(ContentType::Project, $content_id, $actions);

    $this->assertSame($expected, $repository->isReportedHideLifted(ContentType::Project->value, $content_id));
  }

  /**
   * @return \Generator<string, array{bool, list<string>}>
   */
  public static function provideActionsOfAcceptedReports(): \Generator
  {
    $auto_hidden = ContentModerationAction::ACTION_AUTO_HIDDEN;
    $warned = ContentModerationAction::ACTION_ADMIN_WARNED;
    $accepted = ContentModerationAction::ACTION_ADMIN_CONFIRMED;
    $appeal_approved = ContentModerationAction::ACTION_APPEAL_APPROVED;

    yield 'no row' => [false, []];
    yield 'hidden by an admin' => [false, [$accepted]];
    yield 'appeal rejected' => [false, [$accepted, ContentModerationAction::ACTION_APPEALED, ContentModerationAction::ACTION_APPEAL_REJECTED]];
    yield 'appeal approved' => [true, [$accepted, ContentModerationAction::ACTION_APPEALED, $appeal_approved]];
    yield 'hidden again after the appeal' => [false, [$accepted, $appeal_approved, $accepted]];
    yield 'only a warning' => [true, [$warned]];
    yield 'a warning for content the community had hidden' => [false, [$auto_hidden, $warned]];
  }

  /**
   * @param list<string> $actions what happened to the user's project, comment and profile, each
   */
  #[DataProvider('provideAutoHideHistories')]
  public function testCountRecentAutoHidesForUser(int $standing_hides, array $actions): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $connection = $em->getConnection();
    $connection->beginTransaction();

    try {
      $username = 'auto-hides-'.bin2hex(random_bytes(6));
      $user = new User();
      $user->setUsername($username);
      $user->setEmail($username.'@localhost.org');
      $user->setPassword('hash');
      $em->persist($user);

      $project = new Project();
      $project->setUser($user);
      $project->setName($username);
      $project->setCatrobatVersionName('1.0');
      $project->setLanguageVersion('0.99');
      $project->setUploadIp('127.0.0.1');
      $project->setFilesize(1);
      $project->setUploadLanguage('en');
      $project->setUploadedAt(new \DateTime());
      $em->persist($project);

      $comment = new UserComment();
      $comment->setUser($user);
      $comment->setUsername($username);
      $comment->setText('text');
      $comment->setProject($project);
      $comment->setUploadDate(new \DateTime());
      $em->persist($comment);
      $em->flush();

      $this->addActions($em, ContentType::Project, (string) $project->getId(), $actions);
      $this->addActions($em, ContentType::Comment, (string) $comment->getId(), $actions);
      $this->addActions($em, ContentType::User, (string) $user->getId(), $actions);
      $repository = $em->getRepository(ContentModerationAction::class);
      $this->assertInstanceOf(ContentModerationActionRepository::class, $repository);

      $this->assertSame(3 * $standing_hides, $repository->countRecentAutoHidesForUser((string) $user->getId(), 90));
    } finally {
      $connection->rollBack();
      $em->clear();
    }
  }

  /**
   * @return \Generator<string, array{int, list<string>}>
   */
  public static function provideAutoHideHistories(): \Generator
  {
    $auto_hidden = ContentModerationAction::ACTION_AUTO_HIDDEN;
    $accepted = ContentModerationAction::ACTION_ADMIN_CONFIRMED;
    $reversed = ContentModerationAction::ACTION_ADMIN_REVERSED;
    $appealed = ContentModerationAction::ACTION_APPEALED;

    yield 'not reviewed yet' => [1, [$auto_hidden]];
    yield 'report accepted' => [1, [$auto_hidden, $accepted]];
    yield 'report rejected' => [0, [$auto_hidden, $reversed]];
    yield 'appeal approved' => [0, [$auto_hidden, $appealed, ContentModerationAction::ACTION_APPEAL_APPROVED]];
    yield 'appeal rejected' => [1, [$auto_hidden, $appealed, ContentModerationAction::ACTION_APPEAL_REJECTED]];
    yield 'hidden again after a rejected report' => [1, [$auto_hidden, $reversed, $auto_hidden]];
    yield 'report rejected on content an admin keeps hidden' => [1, [$auto_hidden, $accepted, ContentModerationAction::ACTION_REPORT_REJECTED]];
  }
}
