<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User;

use App\DB\EntityRepository\User\UserRepository;
use App\Project\ProjectManager;
use App\User\UserManager;
use App\Utils\CanonicalFieldsUpdater;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Finder\TransformedFinder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * @internal
 */
#[CoversClass(UserManager::class)]
#[Group('unit')]
final class UserManagerTest extends TestCase
{
  public function testDecodeTokenRejectsInvalidSegmentCountsAndMalformedPayloads(): void
  {
    $manager = $this->createManager();

    $validPayload = rtrim(strtr(base64_encode('{"username":"alice"}'), '+/', '-_'), '=');

    $this->assertSame([], $manager->decodeToken(''));
    $this->assertSame([], $manager->decodeToken('token-without-dot'));
    $this->assertSame([], $manager->decodeToken('header.'.$validPayload));
    $this->assertSame([], $manager->decodeToken('header.'.$validPayload.'.sig.extra'));
    $this->assertSame([], $manager->decodeToken('header..sig'));
    $this->assertSame([], $manager->decodeToken('header.!!!invalid-base64!!!.sig'));
    $this->assertSame([], $manager->decodeToken('header.'.base64_encode('not-json').'.sig'));
    $this->assertSame([], $manager->decodeToken('header.'.base64_encode('"scalar"').'.sig'));
  }

  public function testDecodeTokenDecodesUnpaddedBase64UrlPayloads(): void
  {
    $manager = $this->createManager();

    // Payload containing both '-' and '_' under base64url with omitted '==' padding (len % 4 === 2).
    $payloadData = ['sub' => '>>>???', 'r' => 1];
    $encoded = rtrim(strtr(base64_encode(json_encode($payloadData, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $this->assertStringContainsString('-', $encoded);
    $this->assertStringContainsString('_', $encoded);

    $this->assertSame($payloadData, $manager->decodeToken('eyJhbGciOiJIUzI1NiJ9.'.$encoded.'.sig'));
  }

  private function createManager(): UserManager
  {
    return new UserManager(
      $this->createStub(CanonicalFieldsUpdater::class),
      $this->createStub(UserPasswordHasherInterface::class),
      $this->createStub(EntityManagerInterface::class),
      $this->createStub(TransformedFinder::class),
      $this->createStub(ProjectManager::class),
      new UrlHelper(new RequestStack()),
      $this->createStub(UserRepository::class),
    );
  }
}
