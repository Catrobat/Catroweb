<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\Entity\User;

use App\DB\Entity\User\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(User::class)]
#[Group('unit')]
final class UserTest extends TestCase
{
  public function testNewUserHasNoIdUntilPersisted(): void
  {
    // Sonata's create form calls getId() on the fresh subject.
    $this->assertNull(new User()->getId());
  }
}
