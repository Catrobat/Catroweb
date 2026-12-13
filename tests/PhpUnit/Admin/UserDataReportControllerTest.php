<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Admin;

use App\Admin\Users\UserDataReport\UserDataReportController;
use App\DB\EntityRepository\User\Notification\NotificationRepository;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sonata\AdminBundle\Admin\AdminInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @internal
 */
#[CoversClass(UserDataReportController::class)]
#[Group('unit')]
final class UserDataReportControllerTest extends TestCase
{
  public function testRetrieveActionThrowsNotFoundWhenUserDoesNotExist(): void
  {
    $userManager = $this->createMock(UserManager::class);
    $userManager->expects($this->once())->method('find')->with('missing-user-id')->willReturn(null);

    $notificationRepository = $this->createMock(NotificationRepository::class);
    $notificationRepository->expects($this->never())->method('findBy');

    $entityManager = $this->createMock(EntityManagerInterface::class);
    $entityManager->expects($this->never())->method('createQuery');

    $controller = new UserDataReportController($userManager, $notificationRepository, $entityManager);

    $admin = $this->createStub(AdminInterface::class);
    new \ReflectionProperty($controller, 'admin')->setValue($controller, $admin);

    $this->expectException(NotFoundHttpException::class);
    $this->expectExceptionMessage('Unable to find user with id: missing-user-id');
    $controller->retrieveAction('missing-user-id');
  }
}
