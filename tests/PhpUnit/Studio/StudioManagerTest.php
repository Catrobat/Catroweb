<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Studio;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioActivity;
use App\DB\Entity\Studio\StudioInvite;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\Studio\StudioProject;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\Notifications\StudioCommentNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\DB\EntityRepository\Studios\StudioActivityRepository;
use App\DB\EntityRepository\Studios\StudioInviteRepository;
use App\DB\EntityRepository\Studios\StudioJoinRequestRepository;
use App\DB\EntityRepository\Studios\StudioProjectRepository;
use App\DB\EntityRepository\Studios\StudioRepository;
use App\DB\EntityRepository\Studios\StudioUserRepository;
use App\DB\EntityRepository\User\Comment\UserCommentRepository;
use App\DB\EntityRepository\User\Notification\NotificationRepository;
use App\Studio\StudioManager;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\Notification\NotificationManager;
use App\User\UserManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @internal
 */
#[CoversClass(StudioManager::class)]
class StudioManagerTest extends KernelTestCase
{
  protected StudioManager $object;

  protected ?UserDataFixtures $user_fixture;

  protected ?ProjectDataFixtures $project_fixture;

  protected ?UserManager $user_manager;

  protected ?Studio $studio;

  protected ?User $user;

  protected EntityManager $entity_manager;

  #[\Override]
  protected function setUp(): void
  {
    self::bootKernel();
    $container = static::getContainer();

    /** @var ManagerRegistry $doctrine */
    $doctrine = $container->get('doctrine');
    $manager = $doctrine->getManager();
    \assert($manager instanceof EntityManager);
    $this->entity_manager = $manager;
    /** @var StudioUserRepository $studio_user_repository */
    $studio_user_repository = $this->entity_manager->getRepository(StudioUser::class);
    $this->object = $this->createManager($studio_user_repository);
    $this->user_manager = $this->service(UserManager::class);
    $this->user_fixture = $this->service(UserDataFixtures::class);
    $this->project_fixture = $this->service(ProjectDataFixtures::class);
    $this->user = $this->user_manager->findUserByUsername('catroweb') ?? $this->user_fixture->insertUser(['name' => 'catroweb', 'password' => '123456']);
    $studio_name = 'testname_'.uniqid();
    $this->studio = $this->object->createStudio($this->user, $studio_name, 'test description');
  }

  private function createManager(
    StudioUserRepository $studio_user_repository,
    ?StudioJoinRequestRepository $studio_join_request_repository = null,
  ): StudioManager {
    /** @var StudioRepository $studio_repository */
    $studio_repository = $this->entity_manager->getRepository(Studio::class);
    /** @var StudioActivityRepository $studio_activity_repository */
    $studio_activity_repository = $this->entity_manager->getRepository(StudioActivity::class);
    /** @var StudioProjectRepository $studio_project_repository */
    $studio_project_repository = $this->entity_manager->getRepository(StudioProject::class);
    /** @var UserCommentRepository $user_comment_repository */
    $user_comment_repository = $this->entity_manager->getRepository(UserComment::class);
    /** @var StudioJoinRequestRepository $default_join_request_repository */
    $default_join_request_repository = $this->entity_manager->getRepository(StudioJoinRequest::class);
    $studio_join_request_repository ??= $default_join_request_repository;
    /** @var ProjectRepository $studio_program_repository */
    $studio_program_repository = $this->entity_manager->getRepository(Project::class);
    /** @var StudioInviteRepository $studio_invite_repository */
    $studio_invite_repository = $this->entity_manager->getRepository(StudioInvite::class);
    $parameter_bag = $this->createStub(ParameterBagInterface::class);
    $notification_manager = $this->createStub(NotificationManager::class);
    $image_variant_generator = $this->createStub(\App\Storage\Images\ImageVariantGenerator::class);
    $image_variant_url_builder = $this->createStub(\App\Storage\Images\ImageVariantUrlBuilder::class);

    return new StudioManager(
      $this->entity_manager,
      $studio_repository,
      $studio_activity_repository,
      $studio_project_repository,
      $studio_user_repository,
      $user_comment_repository,
      $studio_join_request_repository,
      $studio_program_repository,
      $parameter_bag,
      $notification_manager,
      $image_variant_generator,
      $image_variant_url_builder,
      $studio_invite_repository,
    );
  }

  /**
   * @template T of object
   *
   * @param class-string<T> $id
   *
   * @return T
   */
  private function service(string $id): object
  {
    $service = self::getContainer()->get($id);
    $this->assertInstanceOf($id, $service);

    return $service;
  }

  #[\Override]
  protected function tearDown(): void
  {
    if (!isset($this->studio, $this->user)) { // setUp() sets the studio last
      parent::tearDown();

      return;
    }

    $this->object->deleteStudio($this->studio, $this->user);
    $this->entity_manager->close();
    parent::tearDown();
  }

  #[Group('integration')]
  public function testCreateDeleteStudio(): void
  {
    $this->assertInstanceOf(Studio::class, $this->studio);
    $this->assertNotNull($this->object->findStudioUser($this->user, $this->studio));
    $this->assertCount(1, $this->object->findAllStudioActivities($this->studio));
    $this->assertSame($this->studio, $this->object->findStudioById($this->studio->getId()));
    $studio_cloned = clone $this->studio;
    $this->object->deleteStudio($this->studio, $this->user);
    $this->assertNull($this->object->findStudioById($studio_cloned->getId()));
    $this->assertNull($this->object->findStudioUser($this->user, $studio_cloned));
    $this->assertEmpty($this->object->findAllStudioActivities($studio_cloned));
  }

  #[Group('integration')]
  public function testEditStudio(): void
  {
    $newStudio = clone $this->studio;
    $newStudio->setName('new studio name '.uniqid());
    $newStudio->setDescription('new studio description');
    $this->assertSame($newStudio, $this->object->changeStudio($this->user, $newStudio));
    $this->assertNotSame($this->studio, $newStudio);
  }

  #[Group('integration')]
  public function testAddAndRemoveStudioUsers(): void
  {
    $newUser = $this->user_fixture->insertUser(['name' => 'amrdiab_'.uniqid(), 'password' => '123456']);
    $this->assertFalse($this->object->isUserInStudio($newUser, $this->studio));
    $newStudioUser = $this->object->addUserToStudio($this->user, $this->studio, $newUser);
    $this->assertInstanceOf(StudioUser::class, $newStudioUser);
    $this->assertSame($newUser, $newStudioUser->getActivity()?->getUser(), 'The join is the activity of the person who joined, not of the admin');
    $this->assertSame($newStudioUser, $this->object->findStudioUser($newUser, $this->studio));
    $this->assertNotNull($this->object->findStudioUser($newUser, $this->studio));
    $newUser_cloned = clone $newUser;
    $this->object->deleteUserFromStudio($this->user, $this->studio, $newUser);
    $this->assertNull($this->object->findStudioUser($newUser_cloned, $this->studio));
  }

  #[Group('integration')]
  public function testDatabaseRejectsAMembershipAddedByAParallelRequest(): void
  {
    $this->assertInstanceOf(User::class, $this->user);
    $this->assertInstanceOf(Studio::class, $this->studio);
    $newUser = $this->service(UserDataFixtures::class)->insertUser(['name' => 'racer_'.uniqid(), 'password' => '123456']);
    $this->assertInstanceOf(StudioUser::class, $this->object->addUserToStudio($this->user, $this->studio, $newUser));
    $activities = $this->object->countStudioActivities($this->studio);

    try {
      $this->createManagerWithStaleLookup($newUser)->addUserToStudio($this->user, $this->studio, $newUser);
      $this->fail('The second membership row must be rejected');
    } catch (UniqueConstraintViolationException) {
    }

    $this->reopenEntityManager();
    $this->assertInstanceOf(Studio::class, $this->studio);
    $this->assertSame(2, $this->object->countStudioUsers($this->studio));
    $this->assertSame($activities, $this->object->countStudioActivities($this->studio), 'The activity of the rejected join must not stay');
  }

  #[Group('integration')]
  #[DataProvider('inviteUseLimits')]
  public function testInviteJoinLosingARaceIsAlreadyMemberAndKeepsTheUse(int $max_uses): void
  {
    $this->assertInstanceOf(User::class, $this->user);
    $this->assertInstanceOf(Studio::class, $this->studio);
    $newUser = $this->service(UserDataFixtures::class)->insertUser(['name' => 'invitee_'.uniqid(), 'password' => '123456']);
    $invite = $this->object->createStudioInvite($this->user, $this->studio, $max_uses, null);
    $this->assertInstanceOf(StudioInvite::class, $invite);
    $invite_id = $invite->getId();
    $this->assertSame(StudioManager::INVITE_JOINED, $this->object->joinStudioWithInvite($newUser, $invite));
    $activities = $this->object->countStudioActivities($this->studio);

    $this->assertSame(StudioManager::INVITE_ALREADY_MEMBER, $this->createManagerWithStaleLookup($newUser)->joinStudioWithInvite($newUser, $invite));

    $this->reopenEntityManager();
    $this->assertInstanceOf(Studio::class, $this->studio);
    $this->assertSame(2, $this->object->countStudioUsers($this->studio));
    $this->assertSame($activities, $this->object->countStudioActivities($this->studio));
    $this->assertSame(1, (int) $this->entity_manager->getConnection()->fetchOne('SELECT uses FROM studio_invites WHERE id = ?', [$invite_id]));
  }

  public static function inviteUseLimits(): iterable
  {
    yield 'uses left: the database rejects the row' => [5];
    yield 'last use taken by the winner' => [1];
  }

  /**
   * The first lookup of this user misses, as it does for a request that checked before a parallel one committed.
   */
  private function createManagerWithStaleLookup(User $user): StudioManager
  {
    /** @var StudioUserRepository $repository */
    $repository = $this->entity_manager->getRepository(StudioUser::class);
    $stale = true;
    $stub = $this->createStub(StudioUserRepository::class);
    $stub->method('findStudioUser')->willReturnCallback(
      static function (?UserInterface $looked_up, Studio $studio) use ($repository, $user, &$stale): ?StudioUser {
        if ($stale && $looked_up === $user) {
          $stale = false;

          return null;
        }

        return $repository->findStudioUser($looked_up, $studio);
      },
    );

    return $this->createManager($stub);
  }

  /**
   * A rejected insert closes the entity manager: reopen it and reload what tearDown deletes.
   */
  private function reopenEntityManager(): void
  {
    $this->assertInstanceOf(Studio::class, $this->studio);
    $studio_id = (string) $this->studio->getId();
    $doctrine = self::getContainer()->get('doctrine');
    $this->assertInstanceOf(ManagerRegistry::class, $doctrine);
    $doctrine->resetManager();
    $this->studio = $this->object->findStudioById($studio_id);
    $this->user = $this->user_manager?->findUserByUsername('catroweb');
  }

  #[Group('integration')]
  public function testChangeStudioUserRole(): void
  {
    $newUser = $this->user_fixture->insertUser(['name' => 'leomessi_'.uniqid(), 'password' => '123456']);
    $this->assertNull($this->object->getStudioUserRole($newUser, $this->studio));
    $studioUser = $this->object->addUserToStudio($this->user, $this->studio, $newUser);
    $this->assertInstanceOf(StudioUser::class, $studioUser);

    $this->assertEquals(StudioUser::ROLE_ADMIN, $this->object->getStudioUserRole($this->user, $this->studio));
    $this->assertEquals(StudioUser::ROLE_MEMBER, $this->object->getStudioUserRole($newUser, $this->studio));
    $this->assertNull($this->object->changeStudioUserRole($newUser, $this->studio, $newUser, StudioUser::ROLE_ADMIN));
    $this->entity_manager->refresh($studioUser);
    $this->assertSame(StudioUser::ROLE_MEMBER, $studioUser->getRole());
    $this->assertSame($studioUser, $this->object->changeStudioUserRole($this->user, $this->studio, $newUser, StudioUser::ROLE_ADMIN));
    $this->entity_manager->refresh($studioUser);
    $this->assertEquals(StudioUser::ROLE_ADMIN, $this->object->getStudioUserRole($newUser, $this->studio));
  }

  #[Group('integration')]
  public function testChangeStudioUserStatus(): void
  {
    $newUser = $this->user_fixture->insertUser(['name' => 'lutherking_'.uniqid(), 'password' => '123456']);
    $this->assertNull($this->object->getStudioUserStatus($newUser, $this->studio));
    $studioUser = $this->object->addUserToStudio($this->user, $this->studio, $newUser);
    $this->assertInstanceOf(StudioUser::class, $studioUser);

    $this->assertEquals(StudioUser::STATUS_ACTIVE, $this->object->getStudioUserStatus($newUser, $this->studio));
    $this->assertNull($this->object->changeStudioUserStatus($newUser, $this->studio, $newUser, StudioUser::STATUS_BANNED));
    $this->entity_manager->refresh($studioUser);
    $this->assertSame(StudioUser::STATUS_ACTIVE, $studioUser->getStatus());
    $this->assertSame($studioUser, $this->object->changeStudioUserStatus($this->user, $this->studio, $newUser, StudioUser::STATUS_BANNED));
    $this->entity_manager->refresh($studioUser);
    $this->assertEquals(StudioUser::STATUS_BANNED, $this->object->getStudioUserStatus($newUser, $this->studio));
  }

  #[Group('integration')]
  public function testAddEditRemoveStudioComment(): void
  {
    $adminComment = $this->object->addCommentToStudio($this->user, $this->studio, 'test comment');
    $this->assertNotNull($adminComment);

    $newUser = $this->user_fixture->insertUser(['name' => 'eminem_'.uniqid(), 'password' => '123456']);
    $this->assertNull($this->object->addCommentToStudio($newUser, $this->studio, 'Only members of a studio can add comments'));

    $this->object->addUserToStudio($this->user, $this->studio, $newUser);

    $userComment = $this->object->addCommentToStudio($newUser, $this->studio, 'normal member comment');
    $this->assertNotNull($userComment);

    $adminCommentId = $adminComment->getId();
    $this->assertNotNull($adminCommentId);
    $userComment_2 = $this->object->addCommentToStudio($newUser, $this->studio, 'normal user comment 2');

    $this->assertNull($this->object->editStudioComment($newUser, $adminCommentId, "can't edit comments that are not your own"));

    $this->object->deleteCommentFromStudio($newUser, $adminCommentId);
    $this->assertNotNull($adminComment->getId(), "Can't delete comments that are not your own");

    $userCommentId = $userComment->getId();
    \assert(null !== $userCommentId);
    $this->object->deleteCommentFromStudio($newUser, $userCommentId);
    $this->assertNull($userComment->getId());

    $userComment2Id = $userComment_2->getId();
    \assert(null !== $userComment2Id);
    $this->object->deleteCommentFromStudio($newUser, $userComment2Id);
    $this->assertNull($userComment_2->getId());

    $this->assertCount(1, $this->object->findAllStudioComments($this->studio));
    $this->assertEquals(1, $this->object->countStudioComments($this->studio));

    $this->object->deleteCommentFromStudio($this->user, $adminComment->getId());
    $this->assertNull($adminComment->getId());

    $this->assertCount(0, $this->object->findAllStudioComments($this->studio));
    $this->assertEquals(0, $this->object->countStudioComments($this->studio));
  }

  /**
   * @throws \Exception
   */
  #[Group('integration')]
  public function testAddRemoveStudioProject(): void
  {
    $owner_name = 'kitkat_'.uniqid();
    $credit_name = 'peanutbutter_'.uniqid();
    $newUser = $this->user_fixture->insertUser(['name' => $owner_name, 'password' => '123456']);
    $newUser_2 = $this->user_fixture->insertUser(['name' => $credit_name, 'password' => '123456']);
    $project = $this->project_fixture->insertProject(['owned by' => $owner_name, 'name' => 'test prog',
      'description' => 'test desc', 'credit' => $credit_name, ]);
    $studio_project = $this->object->addProjectToStudio($newUser, $this->studio, $project);
    $this->assertNull($studio_project);
    $this->object->addUserToStudio($this->user, $this->studio, $newUser);
    $this->object->addUserToStudio($this->user, $this->studio, $newUser_2);

    $studio_project = $this->object->addProjectToStudio($newUser, $this->studio, $project);
    $this->assertInstanceOf(StudioProject::class, $studio_project);
    $this->object->deleteProjectFromStudio($newUser_2, $this->studio, $project);
    $this->assertNotNull($this->object->findStudioProject($this->studio, $project));
    $this->object->deleteProjectFromStudio($newUser, $this->studio, $project);
    $this->assertNull($this->object->findStudioProject($this->studio, $project));
    $this->object->addProjectToStudio($newUser_2, $this->studio, $project);
    $this->object->deleteProjectFromStudio($newUser, $this->studio, $project);
    $this->assertNull($this->object->findStudioProject($this->studio, $project));
    $this->object->addProjectToStudio($newUser, $this->studio, $project);
    $this->object->deleteProjectFromStudio($this->user, $this->studio, $project);
    $this->assertNull($this->object->findStudioProject($this->studio, $project));
    $this->assertCount(0, $this->object->findAllStudioProjects($this->studio));
  }

  #[Group('integration')]
  public function testAddRemoveStudioCommentReplies(): void
  {
    $studioComment = $this->object->addCommentToStudio($this->user, $this->studio, 'test comment');
    $replies = ['test reply 1', 'test reply 2'];
    $this->object->addCommentToStudio($this->user, $this->studio, $replies[0], $studioComment->getId());
    $this->object->addCommentToStudio($this->user, $this->studio, $replies[1], $studioComment->getId());
    $this->assertEquals(2, $this->object->countCommentReplies($studioComment->getId()));
    $replyTexts = array_map(
      static fn (UserComment $reply) => $reply->getText(),
      $this->object->findCommentReplies($studioComment->getId()),
    );
    sort($replyTexts);
    sort($replies);
    $this->assertEquals($replies, $replyTexts);

    $this->object->deleteCommentFromStudio($this->user, $studioComment->getId());

    $this->assertEquals(0, $this->object->countStudioComments($this->studio));
  }

  #[Group('integration')]
  public function testDeletingACommentRemovesItsNotificationsAndThoseOfItsReplies(): void
  {
    $this->assertInstanceOf(User::class, $this->user);
    $this->assertInstanceOf(Studio::class, $this->studio);
    $this->assertInstanceOf(UserDataFixtures::class, $this->user_fixture);
    $manager = $this->service(StudioManager::class);
    $notifications = $this->service(NotificationRepository::class);
    $author = $this->user_fixture->insertUser(['name' => 'author_'.uniqid()]);
    $member = $this->user_fixture->insertUser(['name' => 'member_'.uniqid()]);
    $manager->addUserToStudio($this->user, $this->studio, $author);
    $manager->addUserToStudio($this->user, $this->studio, $member);

    $deleted = $manager->addCommentToStudio($author, $this->studio, 'deleted later');
    $this->assertInstanceOf(UserComment::class, $deleted);
    $manager->addCommentToStudio($author, $this->studio, 'a reply', (string) $deleted->getId());
    $kept = $manager->addCommentToStudio($author, $this->studio, 'stays');
    $this->assertInstanceOf(UserComment::class, $kept);
    $this->assertSame(3, $notifications->getUnseenCounts($member)['studio']);

    // Deleting is another request, which has not loaded the notifications.
    foreach ($notifications->findBy(['user' => [$member, $this->user]]) as $notification) {
      $this->entity_manager->detach($notification);
    }
    $manager->deleteCommentFromStudio($author, (string) $deleted->getId());

    $left = $notifications->findBy(['user' => $member]);
    $this->assertCount(1, $left);
    $this->assertInstanceOf(StudioCommentNotification::class, $left[0]);
    $this->assertSame($kept, $left[0]->getComment());
  }

  #[Group('integration')]
  public function testEditAndDeleteGuardMissingEntitiesAndOrphanedComments(): void
  {
    $this->assertInstanceOf(User::class, $this->user);
    $this->assertInstanceOf(Studio::class, $this->studio);
    $this->assertInstanceOf(ProjectDataFixtures::class, $this->project_fixture);

    $this->assertNull($this->object->editStudioComment($this->user, 'nonexistent-comment-id', 'edited'));
    $this->object->deleteCommentFromStudio($this->user, 'nonexistent-comment-id');

    // Deleting a project that does not belong to the studio must be a safe no-op.
    $unlinkedProject = $this->project_fixture->insertProject(['owned by' => $this->user->getUsername(), 'name' => 'unlinked '.uniqid()]);
    $this->object->deleteProjectFromStudio($this->user, $this->studio, $unlinkedProject);

    // An orphaned studio comment (null author) must still be deletable by a studio admin.
    $comment = $this->object->addCommentToStudio($this->user, $this->studio, 'orphaned comment');
    $this->assertInstanceOf(UserComment::class, $comment);
    $commentId = (string) $comment->getId();
    $this->entity_manager->getConnection()->executeStatement('UPDATE user_comment SET user_id = NULL WHERE id = ?', [$commentId]);
    $this->entity_manager->refresh($comment);

    $this->assertNull($this->object->editStudioComment($this->user, $commentId, 'updated'));
    $this->object->deleteCommentFromStudio($this->user, $commentId);

    $this->assertNull($this->object->findStudioCommentById($commentId));
  }

  #[Group('integration')]
  public function testDatabaseRejectsAProjectAddedByAParallelRequest(): void
  {
    $this->assertInstanceOf(User::class, $this->user);
    $this->assertInstanceOf(Studio::class, $this->studio);
    $this->assertInstanceOf(ProjectDataFixtures::class, $this->project_fixture);

    $project = $this->project_fixture->insertProject([
      'owned by' => $this->user->getUsername(),
      'name' => 'race-project '.uniqid(),
    ]);
    $this->assertInstanceOf(StudioProject::class, $this->object->addProjectToStudio($this->user, $this->studio, $project));
    $activities = $this->object->countStudioActivities($this->studio);

    try {
      $this->object->addProjectToStudio($this->user, $this->studio, $project);
      $this->fail('The second studio project row must be rejected');
    } catch (UniqueConstraintViolationException) {
    }

    $this->reopenEntityManager();
    $this->assertInstanceOf(Studio::class, $this->studio);
    $this->assertSame(1, $this->object->countStudioProjects($this->studio));
    $this->assertSame($activities, $this->object->countStudioActivities($this->studio), 'The activity of the rejected project add must not stay');
  }

  #[Group('integration')]
  public function testDatabaseRejectsAJoinRequestAddedByAParallelRequest(): void
  {
    $this->assertInstanceOf(Studio::class, $this->studio);
    $newUser = $this->service(UserDataFixtures::class)->insertUser(['name' => 'join_racer_'.uniqid(), 'password' => '123456']);
    $this->assertInstanceOf(StudioJoinRequest::class, $this->object->setJoinRequest($newUser, $this->studio, StudioJoinRequest::STATUS_PENDING));

    /** @var StudioUserRepository $studio_user_repository */
    $studio_user_repository = $this->entity_manager->getRepository(StudioUser::class);
    $stale_join_requests = $this->createStub(StudioJoinRequestRepository::class);
    $stale_join_requests->method('findJoinRequestByUserAndStudio')->willReturn(null);

    try {
      $this->createManager($studio_user_repository, $stale_join_requests)
        ->setJoinRequest($newUser, $this->studio, StudioJoinRequest::STATUS_PENDING)
      ;
      $this->fail('The second join request row must be rejected');
    } catch (UniqueConstraintViolationException) {
    }

    $this->reopenEntityManager();
    $this->assertInstanceOf(Studio::class, $this->studio);
    $this->assertSame(1, (int) $this->entity_manager->getConnection()->fetchOne(
      'SELECT COUNT(*) FROM studio_join_requests WHERE studio = ? AND user = ?',
      [$this->studio->getId(), $newUser->getId()],
    ));
  }
}
