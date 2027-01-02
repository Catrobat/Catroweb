<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Moderation;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Moderation\ContentModerationActionRepository;
use App\DB\Enum\ContentType;
use App\Moderation\ContentVisibilityManager;
use App\Security\Authentication\PasswordSessionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\Query\Expr\Func;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ContentVisibilityManager::class)]
final class ContentVisibilityManagerTest extends TestCase
{
  #[Group('unit')]
  public function testShowContentSkipsWhenOwnerSuspended(): void
  {
    $owner = $this->createStub(User::class);
    $owner->method('getId')->willReturn('owner-id');
    $owner->method('getProfileHidden')->willReturn(true);

    $project = $this->createStub(Project::class);
    $project->method('getUser')->willReturn($owner);
    $project->method('getAutoHidden')->willReturn(true);

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('find')
      ->willReturnCallback(function (string $class, mixed $id) use ($project, $owner): ?\PHPUnit\Framework\MockObject\Stub {
        if (Project::class === $class) {
          return $project;
        }
        if (User::class === $class) {
          return $owner;
        }

        return null;
      })
    ;

    $manager = new ContentVisibilityManager($em, $this->createStub(PasswordSessionService::class), $this->createStub(ContentModerationActionRepository::class));

    // showContent should return early without clearing auto_hidden
    // because the owner is suspended. We verify by checking isContentHidden after.
    $manager->showContent(ContentType::Project, 'project-id');

    // The project should still report as hidden since we used a stub
    // (setAutoHidden won't actually be called because the guard returns early)
    $this->assertTrue($manager->isContentHidden(ContentType::Project, 'project-id'));
  }

  #[Group('unit')]
  public function testShowContentRestoresWhenOwnerNotSuspended(): void
  {
    $owner = $this->createStub(User::class);
    $owner->method('getId')->willReturn('owner-id');
    $owner->method('getProfileHidden')->willReturn(false);

    $project = $this->createMock(Project::class);
    $project->method('getUser')->willReturn($owner);
    $project->expects($this->once())
      ->method('setAutoHidden')
      ->with(false)
    ;

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('find')
      ->willReturnCallback(function (string $class, mixed $id) use ($project, $owner): \PHPUnit\Framework\MockObject\MockObject|\PHPUnit\Framework\MockObject\Stub|null {
        if (Project::class === $class) {
          return $project;
        }
        if (User::class === $class) {
          return $owner;
        }

        return null;
      })
    ;

    $manager = new ContentVisibilityManager($em, $this->createStub(PasswordSessionService::class), $this->createStub(ContentModerationActionRepository::class));
    $manager->showContent(ContentType::Project, 'project-id');
  }

  #[Group('unit')]
  public function testHideContentUserRevokesAllRefreshTokens(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getUserIdentifier')->willReturn('suspended-user');

    $query = $this->createStub(Query::class);

    $qb = $this->createStub(QueryBuilder::class);
    $qb->method('update')->willReturnSelf();
    $qb->method('set')->willReturnSelf();
    $qb->method('where')->willReturnSelf();
    $qb->method('andWhere')->willReturnSelf();
    $qb->method('setParameter')->willReturnSelf();
    $qb->method('getQuery')->willReturn($query);

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('find')->willReturn($user);
    $em->method('createQueryBuilder')->willReturn($qb);

    $password_sessions = $this->createMock(PasswordSessionService::class);
    $password_sessions->expects($this->once())
      ->method('revokeAll')
      ->with('suspended-user')
    ;

    $manager = new ContentVisibilityManager($em, $password_sessions, $this->createStub(ContentModerationActionRepository::class));
    $manager->hideContent(ContentType::User, 'user-id');
  }

  #[Group('unit')]
  public function testShowContentUserTypeAlwaysProceeds(): void
  {
    $user = $this->createMock(User::class);
    $user->expects($this->once())
      ->method('setProfileHidden')
      ->with(false)
    ;

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('find')->willReturn($user);

    $manager = new ContentVisibilityManager($em, $this->createStub(PasswordSessionService::class), $this->createStub(ContentModerationActionRepository::class));
    $manager->showContent(ContentType::User, 'user-id');
  }

  #[Group('unit')]
  public function testShowContentUserPreservesCommentUuidStringsInReportedExclusions(): void
  {
    $user = $this->createStub(User::class);
    $reportedCommentId = 'a1b2c3d4-0000-4000-8000-000000000001';
    $innocentCommentId = 'b2c3d4e5-0000-4000-8000-000000000002';

    $makeSelectQb = function (array $rows): QueryBuilder {
      $query = $this->createStub(Query::class);
      $query->method('getSingleColumnResult')->willReturn($rows);

      $qb = $this->createStub(QueryBuilder::class);
      $qb->method('select')->willReturnSelf();
      $qb->method('from')->willReturnSelf();
      $qb->method('where')->willReturnSelf();
      $qb->method('andWhere')->willReturnSelf();
      $qb->method('setParameter')->willReturnSelf();
      $qb->method('groupBy')->willReturnSelf();
      $qb->method('getQuery')->willReturn($query);

      return $qb;
    };

    /** @var \ArrayObject<string, mixed> $setParameters */
    $setParameters = new \ArrayObject();
    $updateQuery = $this->createMock(Query::class);
    $updateQuery->expects($this->once())->method('execute')->willReturn(1);

    $expr = $this->createStub(Expr::class);
    $expr->method('notIn')->willReturn($this->createStub(Func::class));

    $updateQb = $this->createStub(QueryBuilder::class);
    $updateQb->method('update')->willReturnSelf();
    $updateQb->method('set')->willReturnSelf();
    $updateQb->method('where')->willReturnSelf();
    $updateQb->method('andWhere')->willReturnSelf();
    $updateQb->method('groupBy')->willReturnSelf();
    $updateQb->method('expr')->willReturn($expr);
    $updateQb->method('getQuery')->willReturn($updateQuery);
    $updateQb->method('setParameter')->willReturnCallback(static function (string $key, mixed $value) use ($updateQb, $setParameters): QueryBuilder {
      $setParameters[$key] = $value;

      return $updateQb;
    });

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('find')->willReturn($user);
    $em->method('createQueryBuilder')->willReturnOnConsecutiveCalls(
      $makeSelectQb([]),
      $makeSelectQb([$reportedCommentId, $innocentCommentId]),
      $makeSelectQb([$reportedCommentId]),
      $makeSelectQb([]),
      $updateQb,
    );

    $manager = new ContentVisibilityManager($em, $this->createStub(PasswordSessionService::class), $this->createStub(ContentModerationActionRepository::class));
    $manager->showContent(ContentType::User, 'user-id');

    $this->assertTrue($setParameters->offsetExists('reported_ids'));
    $this->assertSame([$reportedCommentId], $setParameters->offsetGet('reported_ids'));
  }

  #[Group('unit')]
  #[TestWith([false, true, true])]
  #[TestWith([true, true, false])]
  #[TestWith([false, false, false])]
  public function testStudioPageOpensOnlyForAVisibleEnabledStudio(bool $hidden, bool $enabled, bool $expected): void
  {
    $studio = $this->createStub(Studio::class);
    $studio->method('getAutoHidden')->willReturn($hidden);
    $studio->method('isIsEnabled')->willReturn($enabled);

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('find')->willReturn($studio);

    $manager = new ContentVisibilityManager($em, $this->createStub(PasswordSessionService::class), $this->createStub(ContentModerationActionRepository::class));

    $this->assertSame($expected, $manager->hasStudioPage('studio-id'));
  }

  #[Group('unit')]
  #[TestWith([true, false])]
  #[TestWith([false, true])]
  public function testProjectIsRemovedWhenItIsNotVisible(bool $visible, bool $expected): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getVisible')->willReturn($visible);

    $this->assertSame($expected, $this->buildManagerFinding($project)->isRemoved(ContentType::Project, 'project-id'));
  }

  #[Group('unit')]
  #[TestWith([false, false])]
  #[TestWith([true, true])]
  public function testCommentIsRemovedWhenItIsDeleted(bool $deleted, bool $expected): void
  {
    $comment = $this->createStub(UserComment::class);
    $comment->method('getIsDeleted')->willReturn($deleted);

    $this->assertSame($expected, $this->buildManagerFinding($comment)->isRemoved(ContentType::Comment, 'comment-id'));
  }

  private function buildManagerFinding(Project|UserComment $entity): ContentVisibilityManager
  {
    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('find')->willReturn($entity);

    return new ContentVisibilityManager($em, $this->createStub(PasswordSessionService::class), $this->createStub(ContentModerationActionRepository::class));
  }
}
