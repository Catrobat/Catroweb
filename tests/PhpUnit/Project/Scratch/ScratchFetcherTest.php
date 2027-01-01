<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\Scratch;

use App\Project\Scratch\Converter\ScratchConversionException;
use App\Project\Scratch\Converter\ScratchFetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[CoversClass(ScratchFetcher::class)]
final class ScratchFetcherTest extends TestCase
{
  public function testTooManyAssetsAreRejectedBeforeAnyDownload(): void
  {
    $requests = 0;
    $client = new MockHttpClient(static function () use (&$requests): MockResponse {
      ++$requests;

      return new MockResponse('');
    });
    $costumes = array_fill(0, ScratchFetcher::MAX_ASSETS + 1, ['md5ext' => md5('').'.svg']);

    try {
      (new ScratchFetcher($client))->fetchAssets(['targets' => [['costumes' => $costumes]]]);
      $this->fail('Too many assets were accepted');
    } catch (ScratchConversionException) {
    }

    $this->assertSame(0, $requests);
  }

  public function testAssetsAreDownloadedAndVerified(): void
  {
    $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('<svg/>'));
    $md5ext = md5('<svg/>').'.svg';

    $this->assertSame([$md5ext => '<svg/>'], (new ScratchFetcher($client))->fetchAssets(['targets' => [['costumes' => [['md5ext' => $md5ext]], 'sounds' => []]]]));
  }

  #[DataProvider('failingScratch')]
  public function testFailuresSayWhetherScratchOrTheProjectIsToBlame(MockResponse $response, int $code): void
  {
    try {
      (new ScratchFetcher(new MockHttpClient($response)))->fetchMetadata(1);
      $this->fail('The failure was not reported');
    } catch (ScratchConversionException $exception) {
      $this->assertSame($code, $exception->getCode());
    }
  }

  /** @return iterable<string, array{MockResponse, int}> */
  public static function failingScratch(): iterable
  {
    yield 'unknown project' => [new MockResponse('', ['http_code' => 404]), ScratchConversionException::NOT_FOUND];
    yield 'Scratch error' => [new MockResponse('', ['http_code' => 503]), ScratchConversionException::UPSTREAM];
    yield 'unreachable' => [new MockResponse('', ['error' => 'Could not resolve host']), ScratchConversionException::UPSTREAM];
  }

  #[DataProvider('olderScratchProjects')]
  public function testProjectsFromOlderScratchVersionsAreExplained(string $body): void
  {
    try {
      (new ScratchFetcher(new MockHttpClient(new MockResponse($body))))->fetchProject(1, ['project_token' => 't']);
      $this->fail('An old project was accepted');
    } catch (ScratchConversionException $exception) {
      $this->assertSame(ScratchFetcher::OLD_SCRATCH_MESSAGE, $exception->getMessage());
    }
  }

  /** @return iterable<string, array{string}> */
  public static function olderScratchProjects(): iterable
  {
    yield 'Scratch 1.x' => ["ScratchV02\x00\x00\x1a"];
    yield 'Scratch 2 zip' => ["PK\x03\x04"];
  }

  #[DataProvider('halfEmojis')]
  public function testHalfAnEmojiDoesNotMakeTheProjectUnreadable(string $json_text, string $expected): void
  {
    $body = '{"targets": [{"name": "'.$json_text.'"}]}';
    $project = (new ScratchFetcher(new MockHttpClient(new MockResponse($body))))->fetchProject(1, ['project_token' => 't']);

    $this->assertSame($expected, $project['targets'][0]['name']);
  }

  /** @return iterable<string, array{string, string}> */
  public static function halfEmojis(): iterable
  {
    yield 'high half' => ['a\ud83d', "a\u{FFFD}"];
    yield 'low half' => ['a\uDE00', "a\u{FFFD}"];
    yield 'high half before text' => ['\ud83dx', "\u{FFFD}x"];
    yield 'two high halves' => ['\ud83d\ud83d', "\u{FFFD}\u{FFFD}"];
    yield 'a whole emoji stays' => ['\ud83d\ude00', '😀'];
    yield 'a whole emoji after a half' => ['\ud83d\ud83d\ude00', "\u{FFFD}😀"];
    yield 'an escaped backslash is no escape' => ['\\\ud83d', '\ud83d'];
    yield 'an escaped backslash before a half' => ['\\\\\ud83d', "\\\u{FFFD}"];
  }

  #[DataProvider('brokenJson')]
  public function testAProjectThatIsNoJsonIsNotBlamedOnAnOlderScratchVersion(string $body): void
  {
    try {
      (new ScratchFetcher(new MockHttpClient(new MockResponse($body))))->fetchProject(1, ['project_token' => 't']);
      $this->fail('A broken project file was accepted');
    } catch (ScratchConversionException $exception) {
      $this->assertSame(ScratchFetcher::INVALID_JSON_MESSAGE, $exception->getMessage());
    }
  }

  /** @return iterable<string, array{string}> */
  public static function brokenJson(): iterable
  {
    yield 'truncated' => ['{"targets": [{"name": "a'];
    yield 'empty' => [''];
  }

  public function testACostumeOrSoundWithoutMd5extIsNamedAfterItsAssetIdAndFormat(): void
  {
    $costume = md5('<svg/>');
    $sound = md5('wav');
    $body = (string) json_encode(['targets' => [[
      'costumes' => [['assetId' => $costume, 'dataFormat' => 'svg'], ['assetId' => $sound, 'dataFormat' => 'png', 'md5ext' => $sound.'.png']],
      'sounds' => [['assetId' => $sound, 'dataFormat' => 'wav'], ['name' => 'no asset']],
    ]]]);
    $project = (new ScratchFetcher(new MockHttpClient(new MockResponse($body))))->fetchProject(1, ['project_token' => 't']);

    $this->assertSame($costume.'.svg', $project['targets'][0]['costumes'][0]['md5ext']);
    $this->assertSame($sound.'.png', $project['targets'][0]['costumes'][1]['md5ext']);
    $this->assertSame($sound.'.wav', $project['targets'][0]['sounds'][0]['md5ext']);
    $this->assertArrayNotHasKey('md5ext', $project['targets'][0]['sounds'][1]);
  }

  public function testScratch2ProjectsAreTranslated(): void
  {
    $project = (new ScratchFetcher(new MockHttpClient(new MockResponse('{"objName": "Stage", "children": [{"objName": "Cat"}]}'))))->fetchProject(1, ['project_token' => 't']);

    $this->assertSame(['Stage', 'Cat'], array_column($project['targets'], 'name'));
  }

  public function testAnOversizedDownloadIsTheProjectsFaultNotScratchs(): void
  {
    $client = new MockHttpClient(new MockResponse(str_repeat('x', 2 * 1024 * 1024)));

    try {
      (new ScratchFetcher($client))->fetchMetadata(1); // capped at 1 MiB
      $this->fail('The oversized download was accepted');
    } catch (ScratchConversionException $exception) {
      $this->assertSame(0, $exception->getCode());
    }
  }

  public function testAFailedAssetIsNotDrownedOutByItsUnreadSiblings(): void
  {
    // The second response is never read; without cancel() its destructor throws a ClientException at shutdown (fatal).
    $client = new MockHttpClient([new MockResponse('not the checksum'), new MockResponse('', ['http_code' => 404])]);
    $costumes = [['md5ext' => md5('a').'.svg'], ['md5ext' => md5('b').'.svg']];

    $this->expectException(ScratchConversionException::class);
    $this->expectExceptionMessage('Asset does not match its checksum');
    (new ScratchFetcher($client))->fetchAssets(['targets' => [['costumes' => $costumes]]]);
  }

  public function testEmptyTextLayerMd5extIsIgnoredAndNonScalarAssetNameIsRejected(): void
  {
    $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('<svg/>'));
    $md5ext = md5('<svg/>').'.svg';

    $assets = (new ScratchFetcher($client))->fetchAssets([
      'targets' => [
        [
          'costumes' => [['md5ext' => $md5ext, 'textLayerMd5ext' => '']],
          'sounds' => [],
        ],
      ],
    ]);
    $this->assertSame([$md5ext => '<svg/>'], $assets);

    $this->expectException(ScratchConversionException::class);
    $this->expectExceptionMessage('Unexpected asset name.');
    (new ScratchFetcher($client))->fetchAssets([
      'targets' => [
        [
          'costumes' => [['md5ext' => ['invalid']]],
          'sounds' => [],
        ],
      ],
    ]);
  }
}
