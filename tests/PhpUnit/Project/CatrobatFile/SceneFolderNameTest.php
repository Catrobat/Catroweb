<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\CatrobatFile;

use App\Project\CatrobatFile\SceneFolderName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SceneFolderName::class)]
class SceneFolderNameTest extends TestCase
{
  #[DataProvider('provideEncodedNames')]
  public function testEncodesLikeCatroid(string $scene_name, string $expected): void
  {
    $this->assertSame($expected, SceneFolderName::encode($scene_name));
  }

  /**
   * @return array<string, array{string, string}>
   */
  public static function provideEncodedNames(): array
  {
    return [
      'plain name' => ['Scene 1', 'Scene 1'],
      'colon' => ['Level 1: Start', 'Level 1%3A Start'],
      'percent first' => ['100%', '100%25'],
      'percent is not encoded twice' => ['a/b%', 'a%2Fb%25'],
      'all special characters' => ['%"/:<>?\|*', '%25%22%2F%3A%3C%3E%3F%5C%7C%2A'],
      'dot' => ['.', '%2E'],
      'two dots' => ['..', '%2E%2E'],
      'dots inside a name' => ['..a', '..a'],
      'empty' => ['', ''],
      'umlauts and emoji stay' => ['Ünïcode 🎮', 'Ünïcode 🎮'],
    ];
  }
}
