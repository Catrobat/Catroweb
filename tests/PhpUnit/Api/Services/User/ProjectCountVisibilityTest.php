<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\User;

use App\Api\Services\Followers\FollowersApiLoader;
use App\Api\Services\Search\SearchResponseManager;
use App\Api\Services\User\UserResponseManager;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\Project\ProjectManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A user's project count is as long as the project list the viewer gets.
 *
 * @internal
 */
#[CoversClass(UserResponseManager::class)]
#[CoversClass(SearchResponseManager::class)]
#[CoversClass(FollowersApiLoader::class)]
final class ProjectCountVisibilityTest extends KernelTestCase
{
  public function testCountsOnlyTheProjectsTheViewerMaySee(): void
  {
    $entity_manager = $this->service(EntityManagerInterface::class);
    $entity_manager->beginTransaction();

    try {
      $owner = $this->createUser($entity_manager);
      $other = $this->createUser($entity_manager);
      $minor = $this->createUser($entity_manager);
      $minor->setMinor(true);
      $this->createProject($entity_manager, $owner);
      $this->createProject($entity_manager, $owner)->setNotForKids(Project::NOT_FOR_KIDS_MODERATOR);
      $this->createProject($entity_manager, $owner)->setPrivate(true);
      $this->createProject($entity_manager, $owner)->setAutoHidden(true);
      $this->createProject($entity_manager, $owner)->setVisible(false);
      $this->createProject($entity_manager, $owner)->setHasMissingFiles(true);
      $entity_manager->flush();

      // The owner's own list has the private project and the one with lost files, but no hidden ones.
      foreach (['guest' => [null, 2], 'other user' => [$other, 2], 'minor' => [$minor, 1], 'owner' => [$owner, 4]] as $name => [$viewer, $count]) {
        $this->service(TokenStorageInterface::class)->setToken($viewer instanceof User ? new UsernamePasswordToken($viewer, 'api', []) : null);

        $users = $this->service(UserResponseManager::class);
        $this->assertSame($count, $users->createUserProfileResponse($owner, $viewer)->getProjects(), $name.', profile');
        $list = $users->createUsersListResponse([$owner], false, null, 'ALL')->getData();
        $this->assertSame($count, ($list[0] ?? null)?->getProjects(), $name.', user list');
        $this->assertSame($count, $this->service(SearchResponseManager::class)->getBasicUserDataResponse($owner)->getProjects(), $name.', search');
      }

      $followers = $this->service(FollowersApiLoader::class);
      $owner_id = (string) $owner->getId();
      $this->assertSame([$owner_id => 2], $followers->getProjectCountsForUsers([$owner_id]));
      $this->assertSame([$owner_id => 1], $followers->getProjectCountsForUsers([$owner_id], $minor->getId()));
    } finally {
      $entity_manager->rollback();
      $entity_manager->clear();
    }
  }

  public function testDebugBuildsCountOnlyForDebugClients(): void
  {
    $entity_manager = $this->service(EntityManagerInterface::class);
    $entity_manager->beginTransaction();
    $request_stack = $this->service(RequestStack::class);

    try {
      $owner = $this->createUser($entity_manager);
      $this->createProject($entity_manager, $owner);
      $this->createProject($entity_manager, $owner)->setDebugBuild(true);
      $entity_manager->flush();
      $owner_id = (string) $owner->getId();

      foreach (['release client' => ['Catrobat/1.0', 1], 'debug client' => ['Catrobat/1.0 BuildType/debug', 2]] as $name => [$user_agent, $count]) {
        $request_stack->push(new Request(server: ['HTTP_USER_AGENT' => $user_agent]));

        try {
          $this->assertSame($count, $this->service(ProjectManager::class)->countUserProjectsVisibleToCurrentUser($owner_id), $name.', single count');
          $this->assertSame([$owner_id => $count], $this->service(FollowersApiLoader::class)->getProjectCountsForUsers([$owner_id]), $name.', batch count');
        } finally {
          $request_stack->pop();
        }
      }
    } finally {
      $entity_manager->rollback();
      $entity_manager->clear();
    }
  }

  private function createUser(EntityManagerInterface $entity_manager): User
  {
    $name = 'count-'.bin2hex(random_bytes(6));
    $user = new User();
    $user->setUsername($name);
    $user->setEmail($name.'@localhost.org');
    $user->setPassword('hash');
    $user->setEnabled(true);
    $entity_manager->persist($user);

    return $user;
  }

  private function createProject(EntityManagerInterface $entity_manager, User $owner): Project
  {
    $project = new Project();
    $project->setUser($owner);
    $project->setName('Project');
    $project->setCatrobatVersionName('1.0');
    $project->setLanguageVersion('0.99');
    $project->setUploadIp('127.0.0.1');
    $project->setFilesize(1);
    $project->setVisible(true);
    $project->setUploadLanguage('en');
    $project->setUploadedAt(new \DateTime());
    $entity_manager->persist($project);

    return $project;
  }

  /**
   * @template T of object
   *
   * @param class-string<T> $class
   *
   * @return T
   */
  private function service(string $class): object
  {
    $service = self::getContainer()->get($class);
    $this->assertInstanceOf($class, $service);

    return $service;
  }
}
