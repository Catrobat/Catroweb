<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Admin;

use App\Admin\Users\UserAdmin;
use App\DB\Entity\User\User;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\ReindexUserProjects;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[CoversClass(UserAdmin::class)]
final class UserAdminTest extends KernelTestCase
{
  /** @var list<string> */
  private array $reindexed_users = [];

  #[\Override]
  protected function setUp(): void
  {
    $bus = $this->createStub(MessageBusInterface::class);
    $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
      if ($message instanceof ReindexUserProjects) {
        $this->reindexed_users[] = $message->user_id;
      }

      return new Envelope($message);
    });
    self::getContainer()->set('messenger.default_bus', $bus);
  }

  public function testARenameReindexesTheProjectsOfTheAccount(): void
  {
    $user = $this->insertUser();

    $user->setUsername(uniqid('renamed-'));
    $this->getAdmin()->update($user);

    $this->assertSame([$user->getId()], $this->reindexed_users);
  }

  public function testOtherChangesDoNotReindexTheProjects(): void
  {
    $user = $this->insertUser();

    $user->setApproved(true);
    $this->getAdmin()->update($user);

    $this->assertSame([], $this->reindexed_users);
  }

  private function insertUser(): User
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);

    return $users->insertUser(['name' => uniqid('user-')]);
  }

  private function getAdmin(): UserAdmin
  {
    $admin = self::getContainer()->get('admin.block.users.overview');
    $this->assertInstanceOf(UserAdmin::class, $admin);

    return $admin;
  }
}
