<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security\ParentalConsent;

use App\DB\Entity\User\ConsentLog;
use App\DB\Entity\User\User;
use App\Security\ParentalConsent\ParentalConsentService;
use App\System\Mail\MailerAdapter;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\VerifyEmail\Model\VerifyEmailSignatureComponents;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * @internal
 */
#[CoversClass(ParentalConsentService::class)]
final class ParentalConsentMailTest extends TestCase
{
  #[DataProvider('provideDeliveryResults')]
  public function testConsentOnlyLogsQueuedMail(bool $sent): void
  {
    $user = new User();
    $user->setParentEmail('parent@example.org');
    $mailer = $this->createMock(MailerAdapter::class);
    $mailer->expects($this->once())->method('send')->with('parent@example.org', 'subject', 'Email/ParentalConsentEmail.html.twig', $this->anything(), 'consent')->willReturn($sent);
    $manager = $this->createMock(EntityManagerInterface::class);
    $manager->expects($sent ? $this->once() : $this->never())->method('persist')->with($this->callback(static fn (ConsentLog $log): bool => $log->getUser() === $user && 'consent_requested' === $log->getAction() && 'parent@example.org' === $log->getParentEmail()));
    $manager->expects($sent ? $this->once() : $this->never())->method('flush');

    $this->assertSame($sent, $this->service($mailer, $manager)->sendConsentRequest($user));
  }

  /** @return iterable<string, array{bool}> */
  public static function provideDeliveryResults(): iterable
  {
    yield 'queued' => [true];
    yield 'refused' => [false];
  }

  public function testManagementMailUsesItsReservedBudget(): void
  {
    $user = new User();
    $user->setUsername('child');
    $query = $this->createMock(Query::class);
    $query->expects($this->once())->method('getResult')->willReturn([$user]);
    $builder = $this->createStub(QueryBuilder::class);
    foreach (['select', 'from', 'where', 'setParameter'] as $method) {
      $builder->method($method)->willReturnSelf();
    }
    $builder->method('getQuery')->willReturn($query);
    $manager = $this->createMock(EntityManagerInterface::class);
    $manager->method('createQueryBuilder')->willReturn($builder);
    $manager->expects($this->never())->method('persist');
    $mailer = $this->createMock(MailerAdapter::class);
    $mailer->expects($this->once())->method('send')->with('parent@example.org', 'subject', 'Email/ParentManagementEmail.html.twig', ['signedUrl' => 'https://example.org/signed', 'childCount' => 1, 'usernames' => ['child']], 'management')->willReturn(true);

    $this->service($mailer, $manager)->sendManagementLink('parent@example.org');
  }

  private function service(MailerAdapter $mailer, EntityManagerInterface $manager): ParentalConsentService
  {
    $helper = $this->createStub(VerifyEmailHelperInterface::class);
    $helper->method('generateSignature')->willReturn(new VerifyEmailSignatureComponents(new \DateTimeImmutable('+1 hour'), 'https://example.org/signed', time()));
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturn('subject');
    $router = $this->createStub(UrlGeneratorInterface::class);
    $router->method('generate')->willReturn('https://example.org/parents');

    return new ParentalConsentService($helper, $mailer, $translator, new ParameterBag(['umbrellaTheme' => 'pocketcode']), $manager, $router, $this->createStub(UserManager::class));
  }
}
