<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\MediaLibrary;

use App\DB\EntityRepository\MediaLibrary\MediaAssetRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(MediaAssetRepository::class)]
#[Group('unit')]
final class MediaAssetRepositoryTest extends TestCase
{
  #[DataProvider('provideSearches')]
  public function testTheSearchIsMatchedAsTyped(string $search, string $pattern): void
  {
    $this->assertSame($pattern, MediaAssetRepository::containsPattern($search));
  }

  public static function provideSearches(): \Generator
  {
    yield 'plain text' => ['Dog', '%Dog%'];
    yield 'percent sign' => ['100%', '%100\%%'];
    yield 'underscore' => ['my_cat', '%my\_cat%'];
    yield 'backslash' => ['a\b', '%a\\\b%'];
  }
}
