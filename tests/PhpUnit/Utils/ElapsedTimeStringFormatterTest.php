<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Utils;

use App\Utils\ElapsedTimeStringFormatter;
use App\Utils\TimeUtils;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ElapsedTimeStringFormatter::class)]
class ElapsedTimeStringFormatterTest extends TestCase
{
  private MockObject&ElapsedTimeStringFormatter $object;

  /**
   * @throws \Exception
   */
  #[\Override]
  protected function setUp(): void
  {
    $this->object = $this->getMockBuilder(ElapsedTimeStringFormatter::class)
      ->disableOriginalConstructor()
      ->onlyMethods([
        'getFormattedInMinutes',
        'getFormattedInHours',
        'getFormattedInDays',
        'getFormattedInMonths',
        'getFormattedInYears',
      ])
      ->getMock()
    ;
  }

  /**
   * @throws \Exception
   */
  #[Group('unit')]
  #[DataProvider('provideElapsedTimeStringFormatterData')]
  public function testElapsedTimeStringFormatter(string $expected, int $timestamp): void
  {
    $this->object->expects(self::once())->method($this->getExpectedFormatterMethod($expected));
    $this->object->format($timestamp);
  }

  /**
   * @throws \Exception
   */
  public static function provideElapsedTimeStringFormatterData(): \Generator
  {
    TimeUtils::freezeTime(new \DateTime('2015-10-26 13:33:37'));
    $test_time = TimeUtils::getTimestamp();
    yield ['minutes', $test_time + 1];
    yield ['minutes', $test_time];
    yield ['minutes', $test_time - 1];
    yield ['minutes', $test_time - 1000];
    yield ['minutes', $test_time - 3_540];
    yield ['hours', $test_time - 3_541];
    yield ['hours', $test_time - 3_600 * 5];
    yield ['hours', $test_time - 3_600 * 5 - 10];
    yield ['hours', $test_time - 3_600 * 23];
    yield ['days', $test_time - 3_600 * 24];
    yield ['days', $test_time - 82_801];
    yield ['days', $test_time - 86_400 * 5];
    yield ['days', $test_time - 86_400 * 5 - 10];
    yield ['days', $test_time - 86_400 * 6];
    yield ['months', $test_time - 86_400 * 31];
    yield ['months', $test_time - 2_505_601];
    yield ['months', $test_time - 2_629_800 * 6];
    yield ['months', $test_time - 2_629_800 * 6 - 10];
    yield ['months', $test_time - 2_629_800 * 11];
    yield ['years', $test_time - 2_629_800 * 12];
    yield ['years', $test_time - 31_557_600];
    yield ['years', $test_time - 31_557_600 * 3];
    yield ['years', $test_time - 31_557_600 * 3 - 10];
    yield ['years', $test_time - 31_557_600 * 100];
  }

  /**
   * @throws \Exception
   */
  #[Group('unit')]
  #[DataProvider('provideAdditionalTimestampTypes')]
  public function testFormatsDateTimeNumericStringAndInvalidInputs(string $expected, int $expected_value, mixed $timestamp): void
  {
    TimeUtils::freezeTime(new \DateTime('2015-10-26 13:33:37'));

    try {
      $this->object
        ->expects(self::once())
        ->method($this->getExpectedFormatterMethod($expected))
        ->with($expected_value)
      ;

      $this->object->format($timestamp);
    } finally {
      TimeUtils::$freeze_time = null;
    }
  }

  /**
   * @return \Generator<string, array{string, int, mixed}>
   */
  public static function provideAdditionalTimestampTypes(): \Generator
  {
    $frozen = new \DateTime('2015-10-26 13:33:37');
    $now = $frozen->getTimestamp();

    yield 'DateTimeImmutable two hours ago' => ['hours', 2, new \DateTimeImmutable('2015-10-26 11:33:37')];
    yield 'DateTime three days ago' => ['days', 3, new \DateTime('2015-10-23 13:33:37')];
    yield 'numeric string timestamp' => ['minutes', 2, (string) ($now - 120)];
    yield 'finite float timestamp' => ['hours', 2, (float) ($now - 7_200)];
    yield 'infinite float falls back to zero' => ['minutes', 0, INF];
    yield 'NaN float falls back to zero' => ['minutes', 0, NAN];
    yield 'null falls back to zero' => ['minutes', 0, null];
    yield 'non-numeric string falls back to zero' => ['minutes', 0, 'invalid-timestamp'];
  }

  /**
   * @throws \Exception
   */
  #[Group('unit')]
  public function testFormatSinceFormatsTheTimeElapsedSinceTheDate(): void
  {
    TimeUtils::freezeTime(new \DateTime('2015-10-26 13:33:37'));

    try {
      $this->object->expects(self::once())->method('getFormattedInDays')->with(2)->willReturn('2 days ago');

      self::assertSame('2 days ago', $this->object->formatSince(new \DateTimeImmutable('2015-10-24 13:33:37')));
    } finally {
      TimeUtils::$freeze_time = null;
    }
  }

  /** @phpstan-return non-empty-string */
  protected function getExpectedFormatterMethod(string $expected): string
  {
    return match ($expected) {
      'minutes' => 'getFormattedInMinutes',
      'hours' => 'getFormattedInHours',
      'days' => 'getFormattedInDays',
      'months' => 'getFormattedInMonths',
      'years' => 'getFormattedInYears',
      default => throw new \InvalidArgumentException("Unexpected value: {$expected}"),
    };
  }
}
