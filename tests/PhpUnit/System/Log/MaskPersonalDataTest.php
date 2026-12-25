<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Log;

use App\System\Log\MaskPersonalData;
use Bugsnag\BugsnagBundle\Request\SymfonyResolver;
use Bugsnag\Client;
use Bugsnag\Report;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Builds reports with the real Bugsnag client's configuration and callbacks. The pipeline ends in the test, so nothing
 * is sent.
 *
 * @internal
 */
#[CoversClass(MaskPersonalData::class)]
class MaskPersonalDataTest extends KernelTestCase
{
  #[DataProvider('provideSecretBodyFields')]
  public function testSecretBodyFieldIsRedacted(string $field): void
  {
    $request = $this->jsonRequest('/api/users', [$field => 'SECRET', 'dry_run' => 'kept']);

    $params = $this->report($request)['metaData']['request']['params'];

    $this->assertSame([$field => '[FILTERED]', 'dry_run' => 'kept'], $params);
  }

  /**
   * @return \Iterator<string, array{string}>
   */
  public static function provideSecretBodyFields(): \Iterator
  {
    $fields = [
      'id_token', 'refresh_token', 'captcha_token', '_csrf_token', 'password', 'current_password',
      'handoff_code', 'code_verifier', 'code_challenge', 'code', 'credential_id', 'id', 'rawId', 'response',
      'email', 'parent_email', 'username', 'date_of_birth', 'first_name', 'last_name', 'user', 'state',
      'about', 'currently_working_on', 'picture', 'message', 'note', 'reason', 'text', 'query', 'q', 'search',
    ];
    foreach ($fields as $field) {
      yield $field => [$field];
    }
  }

  public function testSecretHeadersAreRedacted(): void
  {
    $request = Request::create('/api/authentication', 'DELETE');
    foreach (['X-Refresh', 'X-Code-Export-Key', 'Authorization', 'Cookie'] as $header) {
      $request->headers->set($header, 'SECRET');
    }
    $request->headers->set('Accept', 'application/json');

    $report = $this->report($request);

    $this->assertStringNotContainsString('SECRET', json_encode($report, JSON_THROW_ON_ERROR));
    $this->assertSame(['application/json'], $report['metaData']['request']['headers']['accept']);
  }

  #[DataProvider('provideUrlsWithSecrets')]
  public function testSecretsInUrlsAreMasked(string $path, string $expected): void
  {
    $request = Request::create('https://localhost'.$path);
    $request->headers->set('Referer', 'https://localhost'.$path);

    $report = $this->report($request);

    $this->assertStringNotContainsString('SECRET', json_encode($report, JSON_THROW_ON_ERROR));
    $this->assertSame('GET '.$expected, $report['context']);
    $this->assertSame('https://localhost'.$expected, $report['metaData']['request']['url']);
    $this->assertSame(['https://localhost'.$expected], $report['metaData']['request']['headers']['referer']);
  }

  /**
   * @return \Iterator<string, array{string, string}>
   */
  public static function provideUrlsWithSecrets(): \Iterator
  {
    yield 'verification link' => ['/app/verify?token=SECRET&signature=SECRET&id=SECRET', '/app/verify'];
    yield 'reset link' => ['/app/reset-password/reset/SECRET', '/app/reset-password/reset/[FILTERED]'];
    yield 'search term' => ['/app/search/SECRET', '/app/search/[FILTERED]'];
    yield 'search term with slashes' => ['/app/search/SECRET/SECRET', '/app/search/[FILTERED]'];
    yield 'email address' => ['/app/user/SECRET@example.org/x', '/app/user/[FILTERED]/x'];
    yield 'encoded email address' => ['/app/user/SECRET%40example.org', '/app/user/[FILTERED]'];
    yield 'email address, encoded twice' => ['/app/user/SECRET%2540example.org', '/app/user/[FILTERED]'];
    yield 'studio invite' => ['/app/studio/join/SECRET', '/app/studio/join/[FILTERED]'];
  }

  public function testEmailsInAllMessagesOfTheChainAreMasked(): void
  {
    $message = "Duplicate entry 'some.one+x@example.org' for key 'email_idx'";
    $error = new \LogicException('Wrapped: '.$message, 0, new \RuntimeException($message));

    $exceptions = $this->report(Request::create('/api/users'), $error)['exceptions'];

    $masked = "Duplicate entry '[FILTERED]' for key 'email_idx'";
    $this->assertSame(['LogicException', 'RuntimeException'], array_column($exceptions, 'errorClass'));
    $this->assertSame(['Wrapped: '.$masked, $masked], array_column($exceptions, 'message'));
  }

  #[DataProvider('provideMessagesWithUrls')]
  public function testUrlsInMessagesAreMasked(string $message, string $expected): void
  {
    $exceptions = $this->report(Request::create('/api/users'), new \RuntimeException($message))['exceptions'];

    $this->assertSame([$expected], array_column($exceptions, 'message'));
  }

  /**
   * @return \Iterator<string, array{string, string}>
   */
  public static function provideMessagesWithUrls(): \Iterator
  {
    yield 'query string' => ['No route for "GET https://localhost/app/verify?token=SECRET" (from "https://localhost/a?b=SECRET")', 'No route for "GET https://localhost/app/verify" (from "https://localhost/a")'];
    yield 'path only' => ['Failed for /app/verify?token=SECRET now', 'Failed for /app/verify now'];
    yield 'search term' => ['Failed for "https://localhost/app/search/SECRET"', 'Failed for "https://localhost/app/search/[FILTERED]"'];
    yield 'no URL' => ['Is it a file? /var/www/a.php:3 (a/b)', 'Is it a file? /var/www/a.php:3 (a/b)'];
  }

  /**
   * @param array<string, string> $body
   */
  private function jsonRequest(string $path, array $body): Request
  {
    return Request::create($path, 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));
  }

  /**
   * @return array<string, mixed>
   */
  private function report(Request $request, \Throwable $error = new \RuntimeException('boom')): array
  {
    $resolver = self::getContainer()->get('bugsnag.resolver');
    $this->assertInstanceOf(SymfonyResolver::class, $resolver);
    $resolver->set($request);

    $client = self::getContainer()->get('bugsnag');
    $this->assertInstanceOf(Client::class, $client);

    $result = null;
    $client->getPipeline()->execute(
      Report::fromPHPThrowable($client->getConfig(), $error),
      static function (Report $report) use (&$result): void {
        $result = $report->toArray();
      }
    );
    $this->assertIsArray($result);
    // Bugsnag adds source code around each frame, which can be this file with its test values.
    foreach (array_keys($result['exceptions']) as $i) {
      unset($result['exceptions'][$i]['stacktrace']);
    }

    return $result;
  }
}
