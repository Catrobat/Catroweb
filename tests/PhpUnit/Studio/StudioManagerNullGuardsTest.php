<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Studio;

use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\DB\EntityRepository\Studios\StudioActivityRepository;
use App\DB\EntityRepository\Studios\StudioInviteRepository;
use App\DB\EntityRepository\Studios\StudioJoinRequestRepository;
use App\DB\EntityRepository\Studios\StudioProjectRepository;
use App\DB\EntityRepository\Studios\StudioRepository;
use App\DB\EntityRepository\Studios\StudioUserRepository;
use App\DB\EntityRepository\User\Comment\UserCommentRepository;
use App\Storage\Images\ImageVariantGenerator;
use App\Storage\Images\ImageVariantUrlBuilder;
use App\Studio\StudioManager;
use App\User\Notification\NotificationManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * @internal
 */
#[CoversClass(StudioManager::class)]
final class StudioManagerNullGuardsTest extends TestCase
{
  #[Group('unit')]
  public function testCountStudioActivitiesReturnsZeroWhenStudioIsNull(): void
  {
    $activity_repository = $this->createMock(StudioActivityRepository::class);
    $activity_repository->expects($this->never())->method('countStudioActivities');

    $manager = $this->createManager(studio_activity_repository: $activity_repository);

    $this->assertSame(0, $manager->countStudioActivities(null));
  }

  #[Group('unit')]
  public function testAddCommentToStudioThrowsLogicExceptionWhenUserHasNoUsername(): void
  {
    $studio_user = $this->createStub(StudioUser::class);
    $studio_user->method('isActive')->willReturn(true);

    $studio_user_repository = $this->createStub(StudioUserRepository::class);
    $studio_user_repository->method('findStudioUser')->willReturn($studio_user);

    $user = $this->createStub(User::class);
    $user->method('getUsername')->willReturn(null);

    $manager = $this->createManager(studio_user_repository: $studio_user_repository);

    $this->expectException(\LogicException::class);
    $manager->addCommentToStudio($user, new Studio(), 'Hello');
  }

  #[Group('unit')]
  public function testGetUserProjectsThrowsLogicExceptionWhenUserHasNoId(): void
  {
    $program_repository = $this->createMock(ProjectRepository::class);
    $program_repository->expects($this->never())->method('getProjectByUserID');

    $manager = $this->createManager(program_repository: $program_repository);

    $this->expectException(\LogicException::class);
    $manager->getUserProjects(new User());
  }

  private function createManager(
    ?StudioActivityRepository $studio_activity_repository = null,
    ?StudioUserRepository $studio_user_repository = null,
    ?ProjectRepository $program_repository = null,
  ): StudioManager {
    return new StudioManager(
      $this->createStub(EntityManagerInterface::class),
      $this->createStub(StudioRepository::class),
      $studio_activity_repository ?? $this->createStub(StudioActivityRepository::class),
      $this->createStub(StudioProjectRepository::class),
      $studio_user_repository ?? $this->createStub(StudioUserRepository::class),
      $this->createStub(UserCommentRepository::class),
      $this->createStub(StudioJoinRequestRepository::class),
      $program_repository ?? $this->createStub(ProjectRepository::class),
      $this->createStub(ParameterBagInterface::class),
      $this->createStub(NotificationManager::class),
      $this->createStub(ImageVariantGenerator::class),
      $this->createStub(ImageVariantUrlBuilder::class),
      $this->createStub(StudioInviteRepository::class),
    );
  }
}
