<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security;

use App\Security\ContentSafety\ContentSafetyScanner;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** @internal */
#[CoversNothing]
class ContentSafetyScannerTest extends TestCase
{
  public function testScanReturnsSafeForCleanImage(): void
  {
    $mockResponse = new MockResponse((string) json_encode([
      'safe' => true,
      'nsfw_score' => 0.05,
      'safe_score' => 0.95,
      'label' => 'safe',
    ]));

    $scanner = new ContentSafetyScanner(
      new MockHttpClient($mockResponse),
      new NullLogger(),
      'http://localhost:5000',
      true,
      0.7,
    );

    $result = $scanner->scanImageBlob('fake-image-data');

    $this->assertTrue($result->safe);
    $this->assertSame('safe', $result->label);
    $this->assertLessThan(0.7, $result->nsfwScore);
    $this->assertNull($result->exposedScore, 'no second score from the scanner: null, not 0');
  }

  public function testScanReturnsUnsafeForNsfwImage(): void
  {
    $mockResponse = new MockResponse((string) json_encode([
      'safe' => false,
      'nsfw_score' => 0.95,
      'safe_score' => 0.05,
      'label' => 'nsfw',
      'exposed_score' => 0.486,
    ]));

    $scanner = new ContentSafetyScanner(
      new MockHttpClient($mockResponse),
      new NullLogger(),
      'http://localhost:5000',
      true,
      0.7,
    );

    $result = $scanner->scanImageBlob('fake-nsfw-data');

    $this->assertFalse($result->safe);
    $this->assertSame('nsfw', $result->label);
    $this->assertSame(0.486, $result->exposedScore);
  }

  public function testScanSkippedWhenDisabled(): void
  {
    $scanner = new ContentSafetyScanner(
      new MockHttpClient(),
      new NullLogger(),
      'http://localhost:5000',
      false,
      0.7,
    );

    $result = $scanner->scanImageBlob('any-data');

    $this->assertTrue($result->safe);
    $this->assertTrue($result->skipped);
  }

  #[DataProvider('provideImageFailures')]
  public function testAnImageTheScannerCannotReadIsInvalidNotUnavailable(int $status): void
  {
    $scanner = new ContentSafetyScanner(
      new MockHttpClient(new MockResponse('{"error": "Invalid image data"}', ['http_code' => $status])),
      new NullLogger(),
      'http://localhost:5000',
      true,
      0.7,
    );

    $result = $scanner->scanImageBlob('not-an-image');

    $this->assertTrue($result->invalid);
    $this->assertFalse($result->unavailable);
  }

  /** @return iterable<string, array{int}> */
  public static function provideImageFailures(): iterable
  {
    yield 'refused' => [400];
    yield 'too large' => [413];
    yield 'failed on this image' => [500];
  }

  #[DataProvider('provideOutages')]
  public function testScanFailsOpenWhenTheScannerIsUnavailable(MockResponse $mockResponse): void
  {
    $scanner = new ContentSafetyScanner(
      new MockHttpClient($mockResponse),
      new NullLogger(),
      'http://localhost:5000',
      true,
      0.7,
    );

    $result = $scanner->scanImageBlob('fake-data');

    $this->assertTrue($result->safe);
    $this->assertTrue($result->unavailable);
    $this->assertFalse($result->invalid);
  }

  /** @return iterable<string, array{MockResponse}> */
  public static function provideOutages(): iterable
  {
    yield 'connection error or timeout' => [new MockResponse('', ['error' => 'timed out'])];
    yield 'bad gateway' => [new MockResponse('', ['http_code' => 502])];
    yield 'service unavailable' => [new MockResponse('', ['http_code' => 503])];
    yield 'gateway timeout' => [new MockResponse('', ['http_code' => 504])];
  }

  public function testScanDataUri(): void
  {
    $mockResponse = new MockResponse((string) json_encode([
      'safe' => true,
      'nsfw_score' => 0.1,
      'safe_score' => 0.9,
      'label' => 'safe',
    ]));

    $scanner = new ContentSafetyScanner(
      new MockHttpClient($mockResponse),
      new NullLogger(),
      'http://localhost:5000',
      true,
      0.7,
    );

    $base64 = base64_encode('fake-image-data');
    $result = $scanner->scanDataUri("data:image/jpeg;base64,{$base64}");

    $this->assertTrue($result->safe);
  }
}
