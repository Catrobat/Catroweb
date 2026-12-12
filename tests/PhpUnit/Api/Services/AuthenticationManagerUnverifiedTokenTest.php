<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services;

use App\Api\Services\AuthenticationManager;
use App\System\Testing\DataFixtures\UserDataFixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[CoversClass(AuthenticationManager::class)]
final class AuthenticationManagerUnverifiedTokenTest extends KernelTestCase
{
  public function testForgedBearerTokenOfAnExistingUserIsNotASignedInUser(): void
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $request_stack = self::getContainer()->get(RequestStack::class);
    $this->assertInstanceOf(RequestStack::class, $request_stack);
    $authentication_manager = self::getContainer()->get(AuthenticationManager::class);
    $this->assertInstanceOf(AuthenticationManager::class, $authentication_manager);

    $victim = $users->insertUser(['name' => 'forged-token-'.uniqid()]);
    $payload = base64_encode(json_encode(['username' => $victim->getUsername()], JSON_THROW_ON_ERROR));
    $request = Request::create('/');
    $request->headers->set('Authorization', 'Bearer header.'.$payload.'.forged-signature');
    $request_stack->push($request);

    $this->assertNull($authentication_manager->getAuthenticatedUser());
  }
}
