<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands;

use App\Security\DefaultSecretsCheck;
use App\System\Commands\CheckSecretsCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversClass(CheckSecretsCommand::class)]
#[CoversClass(DefaultSecretsCheck::class)]
class CheckSecretsCommandTest extends TestCase
{
  private const string OVERRIDE = 'synthetic-override';

  /** @return iterable<string, array{string, string, string, string}> */
  public static function defaults(): iterable
  {
    yield 'application' => ['93055246cfa39f62f5be97928084989a', self::OVERRIDE, self::OVERRIDE, 'APP_SECRET'];
    yield 'JWT' => [self::OVERRIDE, 'catroweb', self::OVERRIDE, 'JWT_PASSPHRASE'];
    yield 'CAPTCHA' => [self::OVERRIDE, self::OVERRIDE, 'default-secret', 'CAPTCHA_SECRET'];
  }

  #[DataProvider('defaults')]
  public function testRejectsEachDefaultWithoutPrintingValues(string $app, string $jwt, string $captcha, string $name): void
  {
    $tester = new CommandTester(new CheckSecretsCommand(new DefaultSecretsCheck($app, $jwt, $captcha)));

    $this->assertSame(Command::FAILURE, $tester->execute([]));
    $this->assertStringContainsString($name, $tester->getDisplay());
    foreach ([$app, $jwt, $captcha] as $value) {
      $this->assertStringNotContainsString($value, $tester->getDisplay());
    }
  }

  public function testAcceptsOverriddenSecrets(): void
  {
    $check = new DefaultSecretsCheck(self::OVERRIDE, self::OVERRIDE, self::OVERRIDE);
    $tester = new CommandTester(new CheckSecretsCommand($check));

    $this->assertSame(Command::SUCCESS, $tester->execute([]));
    $this->assertStringNotContainsString(self::OVERRIDE, $tester->getDisplay());
  }
}
