<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security\ParentalConsent;

use App\DB\Entity\User\ConsentLog;
use App\DB\Entity\User\User;
use App\Security\ParentalConsent\ParentalConsentService;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(ParentalConsentService::class)]
final class ParentalConsentServiceTest extends KernelTestCase
{
  public function testAGrantIsSavedWithItsRecord(): void
  {
    $child = $this->insertPendingChild();

    $this->getService()->confirmConsent($child, '127.0.0.1');

    $this->assertSame('granted', $this->getSavedStatus($child));
    $this->assertSame(1, $this->getEntityManager()->getRepository(ConsentLog::class)->count(['user' => $child, 'action' => 'consent_granted']));
  }

  public function testAGrantIsNotSavedWithoutItsRecord(): void
  {
    $child = $this->insertPendingChild();

    try {
      $this->getService()->confirmConsent($child, str_repeat('1', 46)); // one more than the column holds
      $this->fail('The record should be refused.');
    } catch (DriverException) {
      $this->assertSame('pending', $this->getSavedStatus($child));
    }
  }

  private function insertPendingChild(): User
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);

    return $users->insertUser(['name' => 'child-'.uniqid(), 'consent_status' => 'pending', 'parent_email' => 'parent@example.org']);
  }

  private function getSavedStatus(User $child): mixed
  {
    return $this->getEntityManager()->getConnection()->fetchOne('SELECT consent_status FROM fos_user WHERE id = ?', [$child->getId()]);
  }

  private function getService(): ParentalConsentService
  {
    $service = self::getContainer()->get(ParentalConsentService::class);
    $this->assertInstanceOf(ParentalConsentService::class, $service);

    return $service;
  }

  private function getEntityManager(): EntityManagerInterface
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);

    return $entity_manager;
  }
}
