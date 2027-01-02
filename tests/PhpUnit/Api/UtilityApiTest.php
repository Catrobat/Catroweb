<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\Services\Utility\UtilityApiFacade;
use App\Api\Services\Utility\UtilityApiLoader;
use App\Api\UtilityApi;
use App\DB\Entity\Flavor;
use App\DB\Entity\System\Survey;
use Doctrine\DBAL\Connection;
use OpenAPI\Server\Model\SurveyResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[CoversClass(UtilityApi::class)]
class UtilityApiTest extends TestCase
{
  protected UtilityApi $utility_api;

  protected Stub&UtilityApiFacade $facade;

  protected Stub&Connection $connection;

  /**
   * @throws Exception
   */
  #[\Override]
  protected function setUp(): void
  {
    $this->facade = $this->createStub(UtilityApiFacade::class);
    $this->connection = $this->createStub(Connection::class);
    $this->utility_api = new UtilityApi($this->facade, $this->connection);
  }

  #[Group('unit')]
  public function testHealthCheckOk(): void
  {
    $response_code = 200;
    $response_headers = [];

    $result = $this->utility_api->healthGet($response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);
    $this->assertSame('ok', $result->getStatus());
    $this->assertSame('ok', $result->getDatabase());
    $this->assertNotNull($result->getTimestamp());
  }

  #[Group('unit')]
  public function testHealthCheckDatabaseError(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->connection = $this->createStub(Connection::class);
    $this->connection->method('executeQuery')->willThrowException(new \RuntimeException('Connection refused'));
    $this->utility_api = new UtilityApi($this->facade, $this->connection);

    $result = $this->utility_api->healthGet($response_code, $response_headers);

    $this->assertEquals(Response::HTTP_SERVICE_UNAVAILABLE, $response_code);
    $this->assertSame('degraded', $result->getStatus());
    $this->assertSame('error', $result->getDatabase());
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testSurveyLangCodeGetNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(UtilityApiLoader::class);
    $loader->method('getSurvey')->willReturn(null);
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->utility_api->surveyLangCodeGet('de', '', '', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testSurveyLangCodeGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(UtilityApiLoader::class);
    $loader->method('getSurvey')->willReturn($this->createStub(Survey::class));
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->utility_api->surveyLangCodeGet('de', '', '', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);

    $this->assertInstanceOf(SurveyResponse::class, $response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testSurveyLangCodeGetFlavorPlatform(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(UtilityApiLoader::class);
    $loader->method('getSurvey')->willReturn($this->createStub(Survey::class));
    $flavor = new Flavor();
    $flavor->setName('embroidery');
    $loader->method('getSurveyFlavor')->willReturn($flavor);
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->utility_api->surveyLangCodeGet('de', 'embroidery', 'android', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);

    $this->assertInstanceOf(SurveyResponse::class, $response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testSurveyLangCodeGetFlavor(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(UtilityApiLoader::class);
    $loader->method('getSurvey')->willReturn($this->createStub(Survey::class));
    $flavor = new Flavor();
    $flavor->setName(Flavor::POCKETCODE);
    $loader->method('getSurveyFlavor')->willReturn($flavor);
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->utility_api->surveyLangCodeGet('de', Flavor::POCKETCODE, '', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);

    $this->assertInstanceOf(SurveyResponse::class, $response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testSurveyLangCodeGetFlavorError(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(UtilityApiLoader::class);
    $loader->method('getSurvey')->willReturn($this->createStub(Survey::class));
    $loader->method('getSurveyFlavor')->willReturn(null);
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->utility_api->surveyLangCodeGet('de', 'invalid', '', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_BAD_REQUEST, $response_code);

    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testSurveyLangCodeGetPlatform(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(UtilityApiLoader::class);
    $loader->method('getSurvey')->willReturn($this->createStub(Survey::class));
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->utility_api->surveyLangCodeGet('de', '', 'ios', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);

    $this->assertInstanceOf(SurveyResponse::class, $response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testSurveyLangCodeGetPlatformError(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(UtilityApiLoader::class);
    $loader->method('getSurvey')->willReturn($this->createStub(Survey::class));
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->utility_api->surveyLangCodeGet('de', '', 'windows', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_BAD_REQUEST, $response_code);

    $this->assertNull($response);
  }

  #[Group('unit')]
  public function testLanguagesGetReturnsLocalizedList(): void
  {
    $response_code = 200;
    $response_headers = [];

    $result = $this->utility_api->languagesGet('en', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);
    $this->assertArrayHasKey('en', $result);
    $this->assertSame('English', $result['en']);
    $this->assertArrayHasKey('de', $result);
    $this->assertSame('German', $result['de']);
    $this->assertArrayHasKey('ETag', $response_headers);
    $this->assertSame('Accept-Language', $response_headers['Vary'] ?? null);
    $this->assertArrayHasKey('Cache-Control', $response_headers);
    $this->assertSame('public', $response_headers['Cache-Control']);
  }

  #[Group('unit')]
  public function testLanguagesGetLocalizedToGerman(): void
  {
    $response_code = 200;
    $response_headers = [];

    $result = $this->utility_api->languagesGet('de', $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);
    $this->assertSame('Englisch', $result['en']);
    $this->assertSame('Deutsch', $result['de']);
  }

  #[Group('unit')]
  #[DataProvider('languagePreferenceProvider')]
  public function testLanguagesGetUsesTheBestSupportedPreference(string $header, string $locale, string $display_name): void
  {
    $response_code = 200;
    $response_headers = [];

    $result = $this->utility_api->languagesGet($header, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertSame($display_name, $result['fr-FR']);
    $this->assertSame('"'.$locale.'"', $response_headers['ETag']);
  }

  public static function languagePreferenceProvider(): iterable
  {
    yield 'unsupported first choice' => ['zz-ZZ,de;q=0.9', 'de', 'Französisch (Frankreich)'];
    yield 'quality before header order' => ['fr;q=0.2,zz-ZZ,de;q=0.9', 'de', 'Französisch (Frankreich)'];
    yield 'region is preserved' => ['zz-ZZ,de-AT;q=0.9', 'de_AT', 'Französisch (Frankreich)'];
    yield 'zero quality is excluded' => ['de;q=0', 'en', 'French (France)'];
    yield 'no supported choice' => ['zz-ZZ,xx;q=0.8', 'en', 'French (France)'];
  }

  #[Group('unit')]
  public function testLanguagesGetFiltersLocales(): void
  {
    $response_code = 200;
    $response_headers = [];

    $result = $this->utility_api->languagesGet('en', $response_code, $response_headers);

    foreach (array_keys($result) as $code) {
      $len = strlen((string) $code);
      $this->assertTrue(2 === $len || 5 === $len, "Language code '{$code}' should be 2 or 5 characters");
    }
  }

  #[Group('unit')]
  public function testLanguagesGetUsesHyphenInCodes(): void
  {
    $response_code = 200;
    $response_headers = [];

    $result = $this->utility_api->languagesGet('en', $response_code, $response_headers);

    $this->assertArrayHasKey('en-US', $result);
    $this->assertArrayNotHasKey('en_US', $result);
  }
}
