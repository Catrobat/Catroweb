<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\MediaLibraryApi;
use App\Api\Services\AuthenticationManager;
use App\Api\Services\MediaLibrary\MediaLibraryApiFacade;
use App\Api\Services\MediaLibrary\MediaLibraryApiLoader;
use App\Api\Services\MediaLibrary\MediaLibraryApiProcessor;
use App\Api\Services\MediaLibrary\MediaLibraryRequestValidator;
use App\Api\Services\MediaLibrary\MediaLibraryResponseManager;
use App\Api\Services\Search\SearchQuery;
use App\DB\Entity\Flavor;
use App\DB\Entity\MediaLibrary\MediaAsset;
use App\DB\Entity\MediaLibrary\MediaCategory;
use App\DB\Entity\User\User;
use App\Project\ProtectedProjectFiles;
use OpenAPI\Server\Model\ErrorResponse;
use OpenAPI\Server\Model\MediaAssetResponse;
use OpenAPI\Server\Model\MediaAssetsListResponse;
use OpenAPI\Server\Model\MediaAssetUpdateRequest;
use OpenAPI\Server\Model\MediaCategoriesListResponse;
use OpenAPI\Server\Model\MediaCategoryDetailResponse;
use OpenAPI\Server\Model\MediaCategoryRequest;
use OpenAPI\Server\Model\MediaCategoryResponse;
use OpenAPI\Server\Model\MediaLibraryResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(MediaLibraryApi::class)]
final class MediaLibraryApiTest extends TestCase
{
  protected MediaLibraryApi $api;

  protected Stub&MediaLibraryApiFacade $facade;

  protected RequestStack $request_stack;

  /**
   * @throws Exception
   */
  #[\Override]
  protected function setUp(): void
  {
    $this->facade = $this->createStub(MediaLibraryApiFacade::class);
    $pocketcode = $this->createStub(Flavor::class);
    $flavor_repository = $this->createStub(\App\DB\EntityRepository\FlavorRepository::class);
    $flavor_repository->method('findOneBy')->willReturnCallback(
      static fn (array $criteria): ?Flavor => 'pocketcode' === ($criteria['name'] ?? null) ? $pocketcode : null
    );
    $no_limit = new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage());
    $this->request_stack = new RequestStack();
    $this->api = new MediaLibraryApi($this->facade, $flavor_repository, $no_limit, $this->request_stack);
  }

  // ==================== mediaLibraryGet Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaLibraryGetSuccess(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getCategories')->willReturn([]);
    $this->facade->method('getLoader')->willReturn($loader);

    $response_manager = $this->createStub(MediaLibraryResponseManager::class);
    $library_response = $this->createStub(MediaLibraryResponse::class);
    $response_manager->method('createLibraryOverviewResponse')->willReturn($library_response);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->api->mediaLibraryGet('en', 10, null, null, null, null, 5, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(MediaLibraryResponse::class, $response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaLibraryGetWithSearch(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getAllCategories')->willReturn([]);
    $this->facade->method('getLoader')->willReturn($loader);

    $response_manager = $this->createStub(MediaLibraryResponseManager::class);
    $library_response = $this->createStub(MediaLibraryResponse::class);
    $response_manager->method('createLibraryOverviewResponse')->willReturn($library_response);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->api->mediaLibraryGet('en', 10, null, null, null, 'dog', 5, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(MediaLibraryResponse::class, $response);
  }

  #[Group('unit')]
  public function testMediaLibraryGetRejectsASearchOverTheLimits(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createMock(MediaLibraryApiLoader::class);
    $loader->expects($this->never())->method('getAllCategories');
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->api->mediaLibraryGet('en', 10, null, null, null, str_repeat('a', SearchQuery::MAX_LENGTH + 1), 5, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertInstanceOf(ErrorResponse::class, $response);
  }

  #[Group('unit')]
  public function testMediaAssetsGetRejectsASearchOverTheLimits(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createMock(MediaLibraryApiLoader::class);
    $loader->expects($this->never())->method('getAssetsPaginatedKeyset');
    $this->facade->method('getLoader')->willReturn($loader);

    $search = rtrim(str_repeat('dog ', SearchQuery::MAX_WORDS + 1));
    $response = $this->api->mediaAssetsGet('en', 20, null, null, null, null, $search, 'name', 'asc', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertInstanceOf(ErrorResponse::class, $response);
  }

  // ==================== mediaCategoriesGet Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaCategoriesGetSuccess(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getCategories')->willReturn([]);

    $response_manager = $this->createStub(MediaLibraryResponseManager::class);
    $response_manager->method('getCachedResponse')->willReturn(null);
    $categories_response = $this->createStub(MediaCategoriesListResponse::class);
    $response_manager->method('createCategoriesResponse')->willReturn($categories_response);

    $this->facade->method('getLoader')->willReturn($loader);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->api->mediaCategoriesGet('en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(MediaCategoriesListResponse::class, $response);
  }

  #[Group('unit')]
  public function testMediaCategoriesGetCachesByRequestLocale(): void
  {
    $read_keys = [];
    $write_keys = [];
    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getCategoriesKeyset')->willReturn([]);

    $response_manager = $this->createMock(MediaLibraryResponseManager::class);
    $response_manager->expects($this->never())->method('sanitizeLocale');
    $response_manager->expects($this->exactly(3))->method('getCachedResponse')
      ->willReturnCallback(static function (string $key) use (&$read_keys): null {
        $read_keys[] = $key;

        return null;
      })
    ;
    $response_manager->expects($this->exactly(3))->method('cacheResponse')
      ->willReturnCallback(static function (string $key) use (&$write_keys): void {
        $write_keys[] = $key;
      })
    ;
    $response_manager->method('createCategoriesKeysetResponse')->willReturn(new MediaCategoriesListResponse());

    $this->facade->method('getLoader')->willReturn($loader);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    foreach (['en', 'de_DE', 'en'] as $request_locale) {
      $request = Request::create('/api/media/categories', 'GET');
      $request->setLocale($request_locale);
      $this->request_stack->push($request);

      try {
        $response_code = 0;
        $response_headers = [];
        $this->api->mediaCategoriesGet('fr-FR', 20, null, $response_code, $response_headers);
        $this->assertSame(Response::HTTP_OK, $response_code);
      } finally {
        $this->request_stack->pop();
      }
    }

    $this->assertSame($read_keys, $write_keys);
    $this->assertNotSame($read_keys[0], $read_keys[1]);
    $this->assertSame($read_keys[0], $read_keys[2]);
    $this->assertSame('mediaCategoriesGet_en_20_', $read_keys[0]);
    $this->assertSame('mediaCategoriesGet_de_DE_20_', $read_keys[1]);
  }

  // ==================== mediaCategoriesPost Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaCategoriesPostUnauthorized(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $request = $this->createStub(MediaCategoryRequest::class);

    $response = $this->api->mediaCategoriesPost($request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaCategoriesPostSuccess(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $processor = $this->createStub(MediaLibraryApiProcessor::class);
    $category = $this->createStub(MediaCategory::class);
    $processor->method('createCategory')->willReturn($category);
    $this->facade->method('getProcessor')->willReturn($processor);

    $response_manager = $this->createStub(MediaLibraryResponseManager::class);
    $category_response = $this->createStub(MediaCategoryResponse::class);
    $response_manager->method('createCategoryResponse')->willReturn($category_response);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $request = $this->createStub(MediaCategoryRequest::class);
    $request->method('getName')->willReturn('media_library.category.figures');

    $response = $this->api->mediaCategoriesPost($request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CREATED, $response_code);
    $this->assertInstanceOf(MediaCategoryResponse::class, $response);
  }

  // ==================== Name and author validation ====================

  #[Group('unit')]
  #[DataProvider('provideCategoryNames')]
  public function testMediaCategoriesIdPatchValidatesTheName(string $name, ?string $stored_name): void
  {
    $response_code = 200;
    $response_headers = [];
    $category = $this->createStub(MediaCategory::class);
    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getCategoryById')->willReturn($category);
    $processor = $this->createMock(MediaLibraryApiProcessor::class);
    $processor->expects(null === $stored_name ? $this->never() : $this->once())
      ->method('updateCategory')
      ->with($category, $stored_name, null, null)
    ;
    $this->useMediaAdminWithRealValidator($loader, $processor);

    $this->api->mediaCategoriesIdPatch('category-1', new MediaCategoryRequest(['name' => $name]), 'en', $response_code, $response_headers);

    $this->assertSame(null === $stored_name ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK, $response_code);
  }

  /**
   * @return iterable<string, array{string, string|null}>
   */
  public static function provideCategoryNames(): iterable
  {
    yield 'empty' => ['', null];
    yield 'only spaces' => ['   ', null];
    yield 'surrounding spaces are trimmed' => [' Figures ', 'Figures'];
    yield 'as long as the column' => [str_repeat('ä', 255), str_repeat('ä', 255)];
    yield 'longer than the column' => [str_repeat('a', 256), null];
  }

  #[Group('unit')]
  public function testMediaCategoriesPostRejectsATooLongName(): void
  {
    $response_code = 200;
    $response_headers = [];
    $processor = $this->createMock(MediaLibraryApiProcessor::class);
    $processor->expects($this->never())->method('createCategory');
    $this->useMediaAdminWithRealValidator($this->createStub(MediaLibraryApiLoader::class), $processor);

    $this->api->mediaCategoriesPost(new MediaCategoryRequest(['name' => str_repeat('a', 256)]), 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
  }

  /**
   * @param array<string, string> $fields
   */
  #[Group('unit')]
  #[DataProvider('provideAssetTexts')]
  public function testMediaAssetsIdPatchValidatesNameAndAuthor(array $fields, int $expected_code): void
  {
    $response_code = 200;
    $response_headers = [];
    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getAssetById')->willReturn($this->createStub(MediaAsset::class));
    $processor = $this->createMock(MediaLibraryApiProcessor::class);
    $processor->expects(Response::HTTP_OK === $expected_code ? $this->once() : $this->never())->method('updateAsset');
    $this->useMediaAdminWithRealValidator($loader, $processor);

    $this->api->mediaAssetsIdPatch('asset-1', new MediaAssetUpdateRequest($fields), 'en', $response_code, $response_headers);

    $this->assertSame($expected_code, $response_code);
  }

  /**
   * @return iterable<string, array{array<string, string>, int}>
   */
  public static function provideAssetTexts(): iterable
  {
    yield 'blank name' => [['name' => ' '], Response::HTTP_UNPROCESSABLE_ENTITY];
    yield 'name as long as the column' => [['name' => str_repeat('a', 300)], Response::HTTP_OK];
    yield 'name longer than the column' => [['name' => str_repeat('a', 301)], Response::HTTP_UNPROCESSABLE_ENTITY];
    yield 'empty author clears it' => [['author' => ''], Response::HTTP_OK];
    yield 'author longer than the column' => [['author' => str_repeat('a', 256)], Response::HTTP_UNPROCESSABLE_ENTITY];
  }

  private function useMediaAdminWithRealValidator(MediaLibraryApiLoader $loader, MediaLibraryApiProcessor $processor): void
  {
    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);

    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);
    $this->facade->method('getLoader')->willReturn($loader);
    $this->facade->method('getProcessor')->willReturn($processor);
    $this->facade->method('getResponseManager')->willReturn($this->createStub(MediaLibraryResponseManager::class));
    $this->facade->method('getRequestValidator')->willReturn(new MediaLibraryRequestValidator(
      $this->createStub(ValidatorInterface::class),
      $this->createStub(TranslatorInterface::class),
    ));
  }

  // ==================== mediaCategoriesIdGet Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaCategoriesIdGetNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getCategoryById')->willReturn(null);
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->api->mediaCategoriesIdGet('uuid', 'en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaCategoriesIdGetSuccess(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $category = $this->createStub(MediaCategory::class);
    $loader->method('getCategoryById')->willReturn($category);
    $this->facade->method('getLoader')->willReturn($loader);

    $response_manager = $this->createStub(MediaLibraryResponseManager::class);
    $category_response = $this->createStub(MediaCategoryDetailResponse::class);
    $response_manager->method('createCategoryDetailResponse')->willReturn($category_response);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->api->mediaCategoriesIdGet('uuid', 'en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(MediaCategoryDetailResponse::class, $response);
  }

  // ==================== mediaCategoriesIdPatch Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaCategoriesIdPatchUnauthorized(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $request = $this->createStub(MediaCategoryRequest::class);

    $response = $this->api->mediaCategoriesIdPatch('uuid', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaCategoriesIdPatchNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getCategoryById')->willReturn(null);
    $this->facade->method('getLoader')->willReturn($loader);

    $request = $this->createStub(MediaCategoryRequest::class);

    $response = $this->api->mediaCategoriesIdPatch('uuid', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  // ==================== mediaCategoriesIdDelete Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaCategoriesIdDeleteUnauthorized(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $this->api->mediaCategoriesIdDelete('uuid', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaCategoriesIdDeleteNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getCategoryById')->willReturn(null);
    $this->facade->method('getLoader')->willReturn($loader);

    $this->api->mediaCategoriesIdDelete('uuid', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
  }

  // ==================== mediaAssetsGet Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaAssetsGetSuccess(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getAssetsPaginatedKeyset')->willReturn([]);
    $this->facade->method('getLoader')->willReturn($loader);

    $response_manager = $this->createStub(MediaLibraryResponseManager::class);
    $assets_response = $this->createStub(MediaAssetsListResponse::class);
    $response_manager->method('createAssetsKeysetResponse')->willReturn($assets_response);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->api->mediaAssetsGet('en', 20, null, null, null, null, null, 'name', 'asc', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(MediaAssetsListResponse::class, $response);
  }

  // ==================== mediaAssetsIdGet Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaAssetsIdGetNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getAssetById')->willReturn(null);
    $this->facade->method('getLoader')->willReturn($loader);

    $response = $this->api->mediaAssetsIdGet('uuid', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaAssetsIdGetSuccess(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $asset = $this->createStub(MediaAsset::class);
    $asset->method('getActive')->willReturn(true);
    $loader->method('getAssetById')->willReturn($asset);
    $this->facade->method('getLoader')->willReturn($loader);

    $response_manager = $this->createStub(MediaLibraryResponseManager::class);
    $asset_response = $this->createStub(MediaAssetResponse::class);
    $response_manager->method('createAssetResponse')->willReturn($asset_response);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->api->mediaAssetsIdGet('uuid', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(MediaAssetResponse::class, $response);
  }

  // ==================== mediaAssetsIdDownloadGet Tests ====================

  #[Group('unit')]
  public function testADeactivatedFileCannotBeDownloaded(): void
  {
    $response_code = 200;
    $response_headers = [];

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $asset = $this->createStub(MediaAsset::class);
    $asset->method('getActive')->willReturn(false);
    $loader->method('getAssetById')->willReturn($asset);
    $this->facade->method('getLoader')->willReturn($loader);

    $response_manager = $this->createMock(MediaLibraryResponseManager::class);
    $response_manager->expects($this->never())->method('getAssetFile');
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $this->assertNull($this->api->mediaAssetsIdDownloadGet('uuid', $response_code, $response_headers));
    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
  }

  #[Group('unit')]
  public function testAnSvgIsDownloadedSandboxed(): void
  {
    $response = $this->download('svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

    $this->assertSame(ProtectedProjectFiles::SVG_CSP, $response->headers->get('Content-Security-Policy'));
    $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
  }

  #[Group('unit')]
  public function testARasterImageIsDownloadedWithoutTheSvgSandbox(): void
  {
    $response = $this->download('png', "\x89PNG\r\n\x1a\n");

    $this->assertFalse($response->headers->has('Content-Security-Policy'));
    $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
  }

  #[Group('unit')]
  public function testSlashesInTheNameAreReplacedInTheDownloadFilename(): void
  {
    $response = $this->download('png', "\x89PNG\r\n\x1a\n", 'Yes/No\Maybe');

    $this->assertSame("attachment; filename=uuid.png; filename*=utf-8''Yes_No_Maybe.png", $response->headers->get('Content-Disposition'));
  }

  private function download(string $extension, string $bytes, string $name = 'Dog'): BinaryFileResponse
  {
    $path = tempnam(sys_get_temp_dir(), 'media_');
    $this->assertIsString($path);
    file_put_contents($path, $bytes);

    try {
      $response_code = 200;
      $response_headers = [];

      $loader = $this->createStub(MediaLibraryApiLoader::class);
      $asset = $this->createStub(MediaAsset::class);
      $asset->method('getActive')->willReturn(true);
      $asset->method('getId')->willReturn('uuid');
      $asset->method('getName')->willReturn($name);
      $asset->method('getExtension')->willReturn($extension);
      $loader->method('getAssetById')->willReturn($asset);
      $this->facade->method('getLoader')->willReturn($loader);

      $response_manager = $this->createStub(MediaLibraryResponseManager::class);
      $response_manager->method('getAssetFile')->willReturn(new File($path));
      $this->facade->method('getResponseManager')->willReturn($response_manager);
      $this->facade->method('getProcessor')->willReturn($this->createStub(MediaLibraryApiProcessor::class));

      $response = $this->api->mediaAssetsIdDownloadGet('uuid', $response_code, $response_headers);
    } finally {
      unlink($path);
    }

    $this->assertInstanceOf(BinaryFileResponse::class, $response);

    return $response;
  }

  // ==================== mediaAssetsIdPatch Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaAssetsIdPatchUnauthorized(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $request = $this->createStub(MediaAssetUpdateRequest::class);

    $response = $this->api->mediaAssetsIdPatch('uuid', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaAssetsIdPatchNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getAssetById')->willReturn(null);
    $this->facade->method('getLoader')->willReturn($loader);

    $request = $this->createStub(MediaAssetUpdateRequest::class);

    $response = $this->api->mediaAssetsIdPatch('uuid', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  // ==================== mediaAssetsIdDelete Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaAssetsIdDeleteUnauthorized(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $this->api->mediaAssetsIdDelete('uuid', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaAssetsIdDeleteNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getAssetById')->willReturn(null);
    $this->facade->method('getLoader')->willReturn($loader);

    $this->api->mediaAssetsIdDelete('uuid', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
  }

  // ==================== mediaAssetsPost Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaAssetsPostUnauthorized(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $file = $this->createStub(UploadedFile::class);

    $response = $this->api->mediaAssetsPost($file, 'Dog Image', 'uuid', ['pocketcode'], 'en', null, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaAssetsPostCategoryNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getCategoryById')->willReturn(null);
    $this->facade->method('getLoader')->willReturn($loader);

    $file = $this->createStub(UploadedFile::class);

    $response = $this->api->mediaAssetsPost($file, 'Dog Image', 'uuid', ['pocketcode'], 'en', null, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaAssetsPostValidationError(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $category = $this->createStub(MediaCategory::class);
    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getCategoryById')->willReturn($category);
    $this->facade->method('getLoader')->willReturn($loader);

    $validator = $this->createStub(MediaLibraryRequestValidator::class);
    $validator->method('validateFile')->willReturn(['error']);
    $this->facade->method('getRequestValidator')->willReturn($validator);

    $file = $this->createStub(UploadedFile::class);
    $file->method('getMimeType')->willReturn('image/png');

    $response = $this->api->mediaAssetsPost($file, 'Dog Image', 'uuid', ['pocketcode'], 'en', null, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testMediaAssetsPostSuccess(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $category = $this->createStub(MediaCategory::class);
    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getCategoryById')->willReturn($category);
    $this->facade->method('getLoader')->willReturn($loader);

    $validator = $this->createStub(MediaLibraryRequestValidator::class);
    $validator->method('validateFile')->willReturn([]);
    $this->facade->method('getRequestValidator')->willReturn($validator);

    $processor = $this->createMock(MediaLibraryApiProcessor::class);
    $asset = $this->createStub(MediaAsset::class);
    // The extension follows the sniffed MIME type, not the client's file name.
    $processor->expects($this->once())->method('createAsset')
      ->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), 'png', $this->anything())
      ->willReturn($asset)
    ;
    $this->facade->method('getProcessor')->willReturn($processor);

    $response_manager = $this->createStub(MediaLibraryResponseManager::class);
    $asset_response = $this->createStub(MediaAssetResponse::class);
    $response_manager->method('createAssetResponse')->willReturn($asset_response);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $file = $this->createStub(UploadedFile::class);
    $file->method('getMimeType')->willReturn('image/png');
    $file->method('getClientOriginalExtension')->willReturn('php');

    $response = $this->api->mediaAssetsPost($file, 'Dog Image', 'uuid', ['pocketcode'], 'en', null, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CREATED, $response_code);
    $this->assertInstanceOf(MediaAssetResponse::class, $response);
  }

  #[Group('unit')]
  public function testMediaAssetsIdPatchAllowsNullCategoryIdAndFlavors(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $asset = $this->createStub(MediaAsset::class);
    $loader = $this->createMock(MediaLibraryApiLoader::class);
    $loader->expects($this->once())->method('getAssetById')->with('asset-1')->willReturn($asset);
    $loader->expects($this->never())->method('getCategoryById');
    $this->facade->method('getLoader')->willReturn($loader);

    $processor = $this->createMock(MediaLibraryApiProcessor::class);
    $processor->expects($this->once())
      ->method('updateAsset')
      ->with($asset, 'Updated', null, null, null, null, null)
    ;
    $this->facade->method('getProcessor')->willReturn($processor);

    $response_manager = $this->createStub(MediaLibraryResponseManager::class);
    $asset_response = $this->createStub(MediaAssetResponse::class);
    $response_manager->method('createAssetResponse')->willReturn($asset_response);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->api->mediaAssetsIdPatch('asset-1', new MediaAssetUpdateRequest(['name' => 'Updated']), 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertSame($asset_response, $response);
  }

  #[Group('unit')]
  public function testMediaAssetsIdPatchClearsFlavorsOnEmptyList(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $asset = $this->createStub(MediaAsset::class);
    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getAssetById')->willReturn($asset);
    $this->facade->method('getLoader')->willReturn($loader);

    $processor = $this->createMock(MediaLibraryApiProcessor::class);
    $processor->expects($this->once())
      ->method('updateAsset')
      ->with($asset, null, null, null, [], null, null)
    ;
    $this->facade->method('getProcessor')->willReturn($processor);

    $response_manager = $this->createStub(MediaLibraryResponseManager::class);
    $asset_response = $this->createStub(MediaAssetResponse::class);
    $response_manager->method('createAssetResponse')->willReturn($asset_response);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->api->mediaAssetsIdPatch('asset-1', new MediaAssetUpdateRequest(['flavors' => []]), 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertSame($asset_response, $response);
  }

  #[Group('unit')]
  public function testMediaAssetsIdPatchRejectsUnknownFlavorWithUnprocessableEntity(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $asset = $this->createStub(MediaAsset::class);
    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getAssetById')->willReturn($asset);
    $this->facade->method('getLoader')->willReturn($loader);

    $processor = $this->createMock(MediaLibraryApiProcessor::class);
    $processor->expects($this->never())->method('updateAsset');
    $this->facade->method('getProcessor')->willReturn($processor);

    $response = $this->api->mediaAssetsIdPatch('asset-1', new MediaAssetUpdateRequest(['flavors' => ['pocketcod']]), 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertNull($response);
  }

  #[Group('unit')]
  public function testMediaAssetsPostRejectsUnknownFlavorWithUnprocessableEntity(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('hasRole')->willReturn(true);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $category = $this->createStub(MediaCategory::class);
    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getCategoryById')->willReturn($category);
    $this->facade->method('getLoader')->willReturn($loader);

    $validator = $this->createStub(MediaLibraryRequestValidator::class);
    $validator->method('validateFile')->willReturn([]);
    $this->facade->method('getRequestValidator')->willReturn($validator);

    $processor = $this->createMock(MediaLibraryApiProcessor::class);
    $processor->expects($this->never())->method('createAsset');
    $this->facade->method('getProcessor')->willReturn($processor);

    $file = $this->createStub(UploadedFile::class);
    $file->method('getMimeType')->willReturn('image/png');

    $response = $this->api->mediaAssetsPost($file, 'Dog Image', 'uuid', ['pocketcod'], 'en', null, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertNull($response);
  }
}
