<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\Scratch;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\System\BackgroundJobRepository;
use App\Moderation\TextSanitizer;
use App\Project\ProjectManager;
use App\Project\Scratch\Converter\ScratchConversionException;
use App\Project\Scratch\Converter\ScratchFetcher;
use App\Project\Scratch\Converter\ScratchToCatrobatConverter;
use App\Project\Scratch\ScratchManager;
use App\User\UserManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[CoversClass(ScratchManager::class)]
final class ScratchManagerTest extends TestCase
{
  #[DataProvider('converterVersions')]
  public function testACopyFromAnOlderConverterIsConvertedAgain(?int $version, bool $converts_again): void
  {
    $existing = new Project();
    $existing->setFilesize(1);
    $existing->setUser(new User());
    $existing->setLastModifiedAt(new \DateTime('2026-10-01'));
    $existing->setScratchConverterVersion($version);
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findOneByScratchId')->willReturn($existing);

    $fetcher = $this->createMock(ScratchFetcher::class);
    $fetcher->method('fetchMetadata')->willReturn(['history' => ['modified' => '2026-09-01T10:00:00.000Z'], 'author' => []]);
    // Stops the conversion right where it starts: whether it got there is all this test asks.
    $fetcher->expects($converts_again ? $this->once() : $this->never())->method('fetchProject')->willThrowException(new ScratchConversionException('stop'));

    $manager = new ScratchManager($project_manager, $this->createStub(UserManager::class), $fetcher,
      $this->createStub(ScratchToCatrobatConverter::class), new NullLogger(), $this->createStub(Connection::class),
      $this->createStub(EntityManagerInterface::class), $this->createStub(BackgroundJobRepository::class), $this->createStub(MessageBusInterface::class),
      $this->createStub(TextSanitizer::class));

    try {
      $this->assertSame($existing, $manager->importProject(7, static function (): void {}, null));
    } catch (ScratchConversionException $exception) {
      $this->assertSame('stop', $exception->getMessage());
    }
  }

  /** @return iterable<string, array{?int, bool}> */
  public static function converterVersions(): iterable
  {
    yield 'made by the first converter, before versions were stored' => [null, true];
    yield 'made by an older converter' => [ScratchToCatrobatConverter::VERSION - 1, true];
    yield 'made by the current converter' => [ScratchToCatrobatConverter::VERSION, false];
  }

  #[DataProvider('titlesStoredUnderATakenName')]
  public function testATitleStoredUnderATakenNameGetsTheScratchId(string $title, string $stored): void
  {
    $author = new User();
    $namesake = new Project();
    $namesake->setName($stored);
    $namesake->setScratchId(6);
    $project_manager = $this->createStub(ProjectManager::class);
    // Names match exactly, as in the real lookup.
    $project_manager->method('findOneByNameAndUser')->willReturnCallback(
      static fn (string $name): ?Project => $namesake->getName() === $name ? $namesake : null
    );
    $user_manager = $this->createStub(UserManager::class);
    $user_manager->method('createUserFromScratch')->willReturn($author);
    $sanitizer = $this->createStub(TextSanitizer::class);
    $sanitizer->method('sanitize')->willReturnCallback(static fn (string $text): string => str_replace("\u{200B}", '', $text));

    $fetcher = $this->createMock(ScratchFetcher::class);
    $fetcher->method('fetchMetadata')->willReturn(['title' => $title, 'author' => []]);
    $fetcher->expects($this->once())->method('fetchProject')
      ->with(7, $this->callback(static fn (array $metadata): bool => 'Foo (7)' === $metadata['title']))
      ->willThrowException(new ScratchConversionException('stop'))
    ;

    $manager = new ScratchManager($project_manager, $user_manager, $fetcher,
      $this->createStub(ScratchToCatrobatConverter::class), new NullLogger(), $this->createStub(Connection::class),
      $this->createStub(EntityManagerInterface::class), $this->createStub(BackgroundJobRepository::class), $this->createStub(MessageBusInterface::class), $sanitizer);

    $this->expectExceptionMessage('stop');
    $manager->importProject(7, static function (): void {}, null);
  }

  /** @return iterable<string, array{string, string}> */
  public static function titlesStoredUnderATakenName(): iterable
  {
    yield 'with a space at the end, which is stored too' => ['Foo ', 'Foo '];
    yield 'with an invisible character, which is not stored' => ["Foo\u{200B}", 'Foo'];
  }

  #[DataProvider('conversionTimeLimits')]
  public function testConversionRestoresTheCallersTimeLimit(int $time_limit, bool $fails): void
  {
    $project = new Project();
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('addProject')->willReturn($project);
    $user_manager = $this->createStub(UserManager::class);
    $user_manager->method('createUserFromScratch')->willReturn(new User());
    $fetcher = $this->createMock(ScratchFetcher::class);
    $fetcher->method('fetchMetadata')->willReturn(['history' => ['modified' => '2026-09-01T10:00:00.000Z'], 'title' => 'Project', 'author' => []]);
    $fetcher->expects($this->once())->method('fetchProject')->willReturnCallback(function () use ($fails): array {
      $this->assertSame(120, (int) ini_get('max_execution_time'));
      if ($fails) {
        throw new ScratchConversionException('stop');
      }

      return [];
    });
    $converter = $this->createStub(ScratchToCatrobatConverter::class);
    $converter->method('convert')->willReturnCallback(static function (int $id, array $project, array $metadata, array $assets, ?string $thumbnail, string $archive): array {
      file_put_contents($archive, 'test');

      return [];
    });
    $manager = new ScratchManager($project_manager, $user_manager, $fetcher,
      $converter, new NullLogger(), $this->createStub(Connection::class),
      $this->createStub(EntityManagerInterface::class), $this->createStub(BackgroundJobRepository::class), $this->createStub(MessageBusInterface::class),
      $this->createStub(TextSanitizer::class));

    $previous_time_limit = (int) ini_get('max_execution_time');
    set_time_limit($time_limit);
    try {
      if ($fails) {
        $this->expectException(ScratchConversionException::class);
        $this->expectExceptionMessage('stop');
      }
      $this->assertSame($project, $manager->importProject(7, static function (): void {}, null));
    } finally {
      $restored_time_limit = (int) ini_get('max_execution_time');
      set_time_limit($previous_time_limit);
      $this->assertSame($time_limit, $restored_time_limit);
    }
  }

  /** @return iterable<string, array{int, bool}> */
  public static function conversionTimeLimits(): iterable
  {
    yield 'unlimited caller, success' => [0, false];
    yield 'unlimited caller, failure' => [0, true];
    yield 'limited caller, success' => [45, false];
    yield 'limited caller, failure' => [45, true];
  }
}
