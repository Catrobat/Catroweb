<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Utils;

use App\Utils\RequestHelper;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[CoversClass(RequestHelper::class)]
class RequestHelperTest extends TestCase
{
  public function testGetRequestStackAndCurrentRequest(): void
  {
    $stack = new RequestStack();
    $helper = new RequestHelper($stack);

    Assert::assertSame($stack, $helper->getRequestStack());
    Assert::assertNull($helper->getCurrentRequest());

    $request = new Request();
    $stack->push($request);

    Assert::assertSame($request, $helper->getCurrentRequest());
  }

  public function testIsDebugBuildRequestReturnsFalseWhenNoRequest(): void
  {
    $stack = new RequestStack();
    $helper = new RequestHelper($stack);

    Assert::assertFalse($helper->isDebugBuildRequest());
  }

  public function testIsDebugBuildRequestReturnsFalseWhenUserAgentMissingOrEmpty(): void
  {
    $stack = new RequestStack();
    $request = new Request();
    $stack->push($request);

    $helper = new RequestHelper($stack);
    Assert::assertFalse($helper->isDebugBuildRequest());

    $request->headers->set('User-Agent', '');
    Assert::assertFalse($helper->isDebugBuildRequest());
  }

  #[DataProvider('debugUserAgentsProvider')]
  public function testIsDebugBuildRequestMatchesDebugToken(string $userAgent, bool $expected): void
  {
    $stack = new RequestStack();
    $request = new Request([], [], [], [], [], ['HTTP_USER_AGENT' => $userAgent]);
    $stack->push($request);

    $helper = new RequestHelper($stack);
    Assert::assertSame($expected, $helper->isDebugBuildRequest());
  }

  /**
   * @return array<string, array{string, bool}>
   */
  public static function debugUserAgentsProvider(): array
  {
    return [
      'start of UA' => ['BuildType/debug PocketCode/1.0', true],
      'middle with spaces' => ['PocketCode/1.0 BuildType/debug Android', true],
      'inside parentheses with semicolon' => ['PocketCode/1.0 (Linux; Android 10; BuildType/debug)', true],
      'case insensitive' => ['buildtype/debug', true],
      'release build' => ['PocketCode/1.0 BuildType/release', false],
      'unrelated UA' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64)', false],
    ];
  }

  public function testGetThemeDefinedInRequestReturnsEmptyWhenNoRequestOrNoHeader(): void
  {
    $stack = new RequestStack();
    $helper = new RequestHelper($stack);
    Assert::assertSame('', $helper->getThemeDefinedInRequest());

    $request = new Request();
    $stack->push($request);
    Assert::assertSame('', $helper->getThemeDefinedInRequest());

    $request->headers->set('User-Agent', '');
    Assert::assertSame('', $helper->getThemeDefinedInRequest());
  }

  #[DataProvider('themeUserAgentsProvider')]
  public function testGetThemeDefinedInRequestExtractsCleanTheme(string $userAgent, string $expectedTheme): void
  {
    $stack = new RequestStack();
    $request = new Request([], [], [], [], [], ['HTTP_USER_AGENT' => $userAgent]);
    $stack->push($request);

    $helper = new RequestHelper($stack);
    Assert::assertSame($expectedTheme, $helper->getThemeDefinedInRequest());
  }

  /**
   * @return array<string, array{string, string}>
   */
  public static function themeUserAgentsProvider(): array
  {
    return [
      'standard theme' => ['PocketCode/1.0 theme/dark', 'dark'],
      'uppercase prefix' => ['PocketCode/1.0 Theme/Light', 'light'],
      'inside parentheses and semicolons' => ['PocketCode/1.0 (Linux; theme/dark; Android)', 'dark'],
      'custom theme with hyphens' => ['PocketCode/1.0 theme/cyber-punk-2077', 'cyber-punk-2077'],
      'at start of UA' => ['theme/amoled PocketCode/1.0', 'amoled'],
      'no theme token' => ['PocketCode/1.0 (Android 11)', ''],
    ];
  }
}
