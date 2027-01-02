<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Controller\Security;

use App\Application\Controller\Security\CompleteRegistrationController;
use App\DB\Entity\User\User;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * @internal
 */
#[CoversClass(CompleteRegistrationController::class)]
final class CompleteRegistrationControllerTest extends WebTestCase
{
  private KernelBrowser $client;

  private User $user;

  #[\Override]
  protected function setUp(): void
  {
    $this->client = self::createClient();
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $this->user = $users->insertUser(['name' => uniqid('oauth-')]);

    // An OAuth account that still has to enter its date of birth.
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);
    $this->user->setDateOfBirth(null);
    $entity_manager->flush();
    $this->client->loginUser($this->user, 'main');
  }

  #[DataProvider('provideRejectedInput')]
  public function testErrorIsShownInTheVisitorsLanguage(string $date_of_birth, string $parent_email, string $message): void
  {
    $this->submit([
      'date_of_birth' => $date_of_birth,
      'parent_email' => 'own' === $parent_email ? (string) $this->user->getEmail() : $parent_email,
    ]);

    $this->assertSelectorTextContains('.alert-danger', $message);
  }

  /**
   * @return iterable<string, array{string, string, string}>
   */
  public static function provideRejectedInput(): iterable
  {
    $child = new \DateTimeImmutable('-10 years')->format('Y-m-d');

    yield 'no real date' => ['2010-02-30', '', 'Das Geburtsdatum ist ungültig'];
    yield 'too young' => [new \DateTimeImmutable('today')->format('Y-m-d'), '', 'Du musst mindestens 3 Jahre alt sein'];
    yield 'no parent email' => [$child, '', 'ist die E-Mail-Adresse eines Elternteils erforderlich'];
    yield 'broken parent email' => [$child, 'parent', 'Die E-Mail-Adresse der Eltern ist ungültig'];
    yield 'own email as parent email' => [$child, 'own', 'muss sich von deiner eigenen E-Mail-Adresse unterscheiden'];
  }

  public function testExpiredFormErrorIsShownInTheVisitorsLanguage(): void
  {
    $this->submit(['_csrf_token' => 'expired']);

    $this->assertSelectorTextContains('.alert-danger', 'Ungültige Anfrage');
  }

  /**
   * @param array<string, string> $fields
   */
  private function submit(array $fields): void
  {
    $server = ['HTTP_ACCEPT_LANGUAGE' => 'de-DE'];
    $page = $this->client->request('GET', '/app/complete-registration', server: $server);
    $this->assertResponseIsSuccessful();
    $token = (string) $page->filter('input[name="_csrf_token"]')->attr('value');

    $this->client->request('POST', '/app/complete-registration', ['_csrf_token' => $token, ...$fields], server: $server);
    $this->client->followRedirect();
  }
}
