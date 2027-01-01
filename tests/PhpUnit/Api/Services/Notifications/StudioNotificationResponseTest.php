<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Notifications;

use App\Api\Services\Notifications\NotificationsResponseManager;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\User\Notifications\ModerationNotification;
use App\DB\Entity\User\Notifications\StudioCommentNotification;
use App\DB\Entity\User\Notifications\StudioDeletionWarningNotification;
use App\DB\Entity\User\Notifications\StudioJoinRequestNotification;
use App\DB\Entity\User\Notifications\StudioProjectNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\Notification\NotificationRepository;
use App\Docs\DocsLibrary;
use App\Moderation\ContentVisibilityManager;
use App\User\UserAvatarService;
use OpenAPI\Server\Model\NotificationResponse;
use OpenAPI\Server\Service\SerializerInterface;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(NotificationsResponseManager::class)]
class StudioNotificationResponseTest extends TestCase
{
  private function createManager(
    ?ContentVisibilityManager $visibility = null,
  ): NotificationsResponseManager {
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnCallback(fn (string $id, array $params = []): string => $id);

    $url_generator = $this->createStub(UrlGeneratorInterface::class);
    $url_generator->method('generate')->willReturnCallback(
      static fn (string $route, array $params = []): string => '/app/studio/'.($params['id'] ?? ''),
    );

    return new NotificationsResponseManager(
      $translator,
      $this->createStub(SerializerInterface::class),
      $this->createStub(CacheItemPoolInterface::class),
      $this->createStub(NotificationRepository::class),
      $visibility ?? $this->createStub(ContentVisibilityManager::class),
      $this->createStub(UserAvatarService::class),
      $url_generator,
      $this->createStub(DocsLibrary::class),
    );
  }

  public function testStudioJoinRequestPopulatesStudioAndStudioName(): void
  {
    $manager = $this->createManager();

    $user = new User();
    $user->setId('user-1');
    $admin = new User();
    $admin->setId('admin-1');
    $studio = $this->createStub(Studio::class);
    $studio->method('getId')->willReturn('studio-123');
    $studio->method('getName')->willReturn('Studio Alpha');

    $notification = new StudioJoinRequestNotification($user, $studio, $admin, 'accepted');

    $response = $manager->createNotificationListResponse([$notification], false, $user);
    /** @var NotificationResponse[] $data */
    $data = $response->getData();

    Assert::assertCount(1, $data);
    Assert::assertSame('studio-123', $data[0]->getStudio());
    Assert::assertSame('Studio Alpha', $data[0]->getStudioName());
  }

  public function testStudioCommentPopulatesStudioAndStudioName(): void
  {
    $manager = $this->createManager();

    $user = new User();
    $user->setId('user-1');
    $comment_user = new User();
    $comment_user->setId('comment-user-1');
    $studio = $this->createStub(Studio::class);
    $studio->method('getId')->willReturn('studio-456');
    $studio->method('getName')->willReturn('Studio Beta');

    $notification = new StudioCommentNotification($user, $studio, $comment_user);

    $response = $manager->createNotificationListResponse([$notification], false, $user);
    /** @var NotificationResponse[] $data */
    $data = $response->getData();

    Assert::assertCount(1, $data);
    Assert::assertSame('studio-456', $data[0]->getStudio());
    Assert::assertSame('Studio Beta', $data[0]->getStudioName());
  }

  public function testStudioProjectPopulatesStudioAndStudioName(): void
  {
    $manager = $this->createManager();

    $user = new User();
    $user->setId('user-1');
    $project_user = new User();
    $project_user->setId('project-user-1');
    $studio = $this->createStub(Studio::class);
    $studio->method('getId')->willReturn('studio-789');
    $studio->method('getName')->willReturn('Studio Gamma');
    $project = new Project();
    $project->setId('proj-1');
    $project->setName('Project 1');

    $notification = new StudioProjectNotification($user, $studio, $project_user, $project);

    $response = $manager->createNotificationListResponse([$notification], false, $user);
    /** @var NotificationResponse[] $data */
    $data = $response->getData();

    Assert::assertCount(1, $data);
    Assert::assertSame('studio-789', $data[0]->getStudio());
    Assert::assertSame('Studio Gamma', $data[0]->getStudioName());
  }

  public function testStudioDeletionWarningPopulatesStudioAndStudioName(): void
  {
    $manager = $this->createManager();

    $user = new User();
    $user->setId('user-1');
    $studio = $this->createStub(Studio::class);
    $studio->method('getId')->willReturn('studio-del');
    $studio->method('getName')->willReturn('Studio Expiring');

    $notification = new StudioDeletionWarningNotification($user, $studio);

    $response = $manager->createNotificationListResponse([$notification], false, $user);
    /** @var NotificationResponse[] $data */
    $data = $response->getData();

    Assert::assertCount(1, $data);
    Assert::assertSame('studio-del', $data[0]->getStudio());
    Assert::assertSame('Studio Expiring', $data[0]->getStudioName());
    Assert::assertSame('catro-notifications.studio-deletion-warning.message', $data[0]->getMessage());
  }

  public function testStudioDeletionWarningHasItsOwnTextForRequesters(): void
  {
    $user = new User();
    $user->setId('user-1');

    $notification = new StudioDeletionWarningNotification($user, for_requester: true);

    /** @var NotificationResponse[] $data */
    $data = $this->createManager()->createNotificationListResponse([$notification], false, $user)->getData();

    Assert::assertSame('catro-notifications.studio-deletion-warning.requester', $data[0]->getMessage());
  }

  public function testStudioModerationNotificationPopulatesStudioAndStudioName(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('getContentName')->willReturn('Moderated Studio');

    $manager = $this->createManager($visibility);

    $user = new User();
    $user->setId('user-1');
    $notification = new ModerationNotification($user, 'studio', 'studio-mod-1', 'admin_hidden', 'Hidden');

    $response = $manager->createNotificationListResponse([$notification], false, $user);
    /** @var NotificationResponse[] $data */
    $data = $response->getData();

    Assert::assertCount(1, $data);
    Assert::assertSame('studio-mod-1', $data[0]->getStudio());
    Assert::assertSame('Moderated Studio', $data[0]->getStudioName());
    Assert::assertNull($data[0]->getUrl(), 'A studio without a page must not be linked');
  }

  public function testStudioModerationNotificationLinksTheStudioPage(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('hasStudioPage')->willReturn(true);

    $user = new User();
    $user->setId('user-1');
    $notification = new ModerationNotification($user, 'studio', 'studio-mod-2', 'admin_warning', 'Warning');

    /** @var NotificationResponse[] $data */
    $data = $this->createManager($visibility)->createNotificationListResponse([$notification], false, $user)->getData();

    Assert::assertSame('/app/studio/studio-mod-2', $data[0]->getUrl());
  }

  public function testStudioCommentModerationNotificationLinksTheStudioPage(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('getCommentStudioId')->willReturn('studio-mod-3');
    $visibility->method('getContentName')->willReturn('Commented Studio');
    $visibility->method('hasStudioPage')->willReturn(true);

    $user = new User();
    $user->setId('user-1');
    $notification = new ModerationNotification($user, 'comment', 'comment-1', 'admin_warning', 'Warning');

    /** @var NotificationResponse[] $data */
    $data = $this->createManager($visibility)->createNotificationListResponse([$notification], false, $user)->getData();

    Assert::assertSame('studio-mod-3', $data[0]->getStudio());
    Assert::assertSame('Commented Studio', $data[0]->getStudioName());
    Assert::assertSame('/app/studio/studio-mod-3', $data[0]->getUrl());
  }
}
