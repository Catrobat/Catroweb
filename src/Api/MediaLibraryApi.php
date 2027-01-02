<?php

declare(strict_types=1);

namespace App\Api;

use App\Api\Services\Base\AbstractApiController;
use App\Api\Services\MediaLibrary\MediaLibraryApiFacade;
use App\Api\Services\MediaLibrary\MediaLibraryRequestValidator;
use App\Api\Services\Search\SearchQuery;
use App\Api\Traits\CursorPaginationTrait;
use App\Api\Traits\KeysetCursorTrait;
use App\DB\Entity\Flavor;
use App\DB\Entity\MediaLibrary\MediaAsset;
use App\DB\Entity\MediaLibrary\MediaFileType as DbMediaFileType;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\FlavorRepository;
use App\Project\ProtectedProjectFiles;
use OpenAPI\Server\Api\MediaLibraryApiInterface;
use OpenAPI\Server\Model\ErrorResponse;
use OpenAPI\Server\Model\MediaAssetResponse;
use OpenAPI\Server\Model\MediaAssetsListResponse;
use OpenAPI\Server\Model\MediaAssetUpdateRequest;
use OpenAPI\Server\Model\MediaCategoriesListResponse;
use OpenAPI\Server\Model\MediaCategoryDetailResponse;
use OpenAPI\Server\Model\MediaCategoryRequest;
use OpenAPI\Server\Model\MediaCategoryResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface as RateLimiterFactory;

class MediaLibraryApi extends AbstractApiController implements MediaLibraryApiInterface
{
  use CursorPaginationTrait;
  use KeysetCursorTrait;
  use RateLimitTrait;

  public function __construct(
    private readonly MediaLibraryApiFacade $facade,
    private readonly FlavorRepository $flavor_repository,
    private readonly RateLimiterFactory $mediaLibraryBurstLimiter,
    private readonly RequestStack $request_stack,
  ) {
  }

  #[\Override]
  public function mediaLibraryGet(
    string $accept_language,
    int $limit,
    ?string $cursor,
    ?string $file_type,
    ?string $flavor,
    ?string $search,
    int $assets_per_category,
    int &$responseCode,
    array &$responseHeaders,
  ): array|object|null {
    $ip = $this->request_stack->getCurrentRequest()?->getClientIp() ?? 'unknown';
    $rate_limit = $this->checkIpRateLimit($ip, $this->mediaLibraryBurstLimiter);
    if (null === $rate_limit) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $this->addRateLimitHeaders($responseHeaders, $rate_limit);

    $db_file_type = $file_type ? $this->convertToDbFileType($file_type) : null;
    $search = null !== $search ? trim($search) : null;
    if ('' === $search) {
      $search = null;
    }

    // Every category is filtered by the search in PHP and queried with it for its preview assets.
    if (null !== $search && null === SearchQuery::words($search)) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return SearchQuery::invalidQueryResponse('search');
    }

    if (null !== $search) {
      // Search uses in-memory filtering with array_slice — must stay offset-based
      $categories = $this->facade->getLoader()->getAllCategories();
    } else {
      $cursor_data = $this->decodeIntKeysetCursor($cursor);
      $categories = $this->facade->getLoader()->getCategoriesKeyset(
        $limit, $cursor_data['value'] ?? null, $cursor_data['id'] ?? null
      );
    }

    $responseCode = Response::HTTP_OK;
    $response = $this->facade->getResponseManager()->createLibraryOverviewResponse(
      $categories,
      $limit,
      $cursor,
      $assets_per_category,
      $db_file_type,
      $flavor,
      $search
    );
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function mediaCategoriesGet(
    string $accept_language,
    int $limit,
    ?string $cursor,
    int &$responseCode,
    array &$responseHeaders,
  ): ?MediaCategoriesListResponse {
    $cursor_data = $this->decodeIntKeysetCursor($cursor);
    if (null === $cursor_data && null !== $cursor && '' !== $cursor) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    // Category names and descriptions are translated into the request's locale (`hl` cookie first), not into the
    // Accept-Language parameter: without it, one visitor's language is served to others.
    $request_locale = $this->request_stack->getCurrentRequest()?->getLocale() ?? 'en';
    $cache_id = sprintf('mediaCategoriesGet_%s_%d_%s', $request_locale, $limit, $cursor ?? '');

    $cached = $this->facade->getResponseManager()->getCachedResponse($cache_id);
    if (null !== $cached) {
      $responseCode = $cached['response_code'];
      $responseHeaders = $cached['response_headers'];

      return $cached['response'];
    }

    $categories = $this->facade->getLoader()->getCategoriesKeyset(
      $limit, $cursor_data['value'] ?? null, $cursor_data['id'] ?? null
    );

    $responseCode = Response::HTTP_OK;
    $response = $this->facade->getResponseManager()->createCategoriesKeysetResponse($categories, $limit);
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);
    $this->facade->getResponseManager()->cacheResponse($cache_id, $responseCode, $responseHeaders, $response);

    return $response;
  }

  #[\Override]
  public function mediaCategoriesPost(
    MediaCategoryRequest $media_category_request,
    string $accept_language,
    int &$responseCode,
    array &$responseHeaders,
  ): ?MediaCategoryResponse {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User || !$user->hasRole(User::ROLE_MEDIA_ADMIN)) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    $name = trim($media_category_request->getName() ?? '');
    if ('' === $name) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    if ([] !== $this->facade->getRequestValidator()->validateCategoryName($name)) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return null;
    }

    $description = $media_category_request->getDescription();
    $priority = $media_category_request->getPriority() ?? 0;

    $category = $this->facade->getProcessor()->createCategory($name, $description, $priority);

    $responseCode = Response::HTTP_CREATED;
    $response = $this->facade->getResponseManager()->createCategoryResponse($category);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function mediaCategoriesIdGet(
    string $id,
    string $accept_language,
    int $limit,
    ?string $cursor,
    int &$responseCode,
    array &$responseHeaders,
  ): ?MediaCategoryDetailResponse {
    $category = $this->facade->getLoader()->getCategoryById($id);
    if (!$category instanceof \App\DB\Entity\MediaLibrary\MediaCategory) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $cursor_data = $this->decodeKeysetCursor($cursor);
    if (null === $cursor_data && null !== $cursor && '' !== $cursor) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return null;
    }

    $assets = $this->facade->getLoader()->getAssetsPaginatedKeyset(
      $limit, $id, null, null, null, 'created_at', 'DESC',
      $cursor_data['value'] ?? null, $cursor_data['id'] ?? null
    );

    $responseCode = Response::HTTP_OK;
    $response = $this->facade->getResponseManager()->createCategoryDetailKeysetResponse($category, $assets, $limit);
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function mediaCategoriesIdPatch(
    string $id,
    MediaCategoryRequest $media_category_request,
    string $accept_language,
    int &$responseCode,
    array &$responseHeaders,
  ): ?MediaCategoryResponse {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User || !$user->hasRole(User::ROLE_MEDIA_ADMIN)) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    $category = $this->facade->getLoader()->getCategoryById($id);
    if (!$category instanceof \App\DB\Entity\MediaLibrary\MediaCategory) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $name = $media_category_request->getName();
    $name = null === $name ? null : trim($name);
    if ([] !== $this->facade->getRequestValidator()->validateCategoryName($name)) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return null;
    }

    $this->facade->getProcessor()->updateCategory(
      $category,
      $name,
      $media_category_request->getDescription(),
      $media_category_request->getPriority()
    );

    $responseCode = Response::HTTP_OK;
    $response = $this->facade->getResponseManager()->createCategoryResponse($category);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function mediaCategoriesIdDelete(
    string $id,
    string $accept_language,
    int &$responseCode,
    array &$responseHeaders,
  ): void {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User || !$user->hasRole(User::ROLE_MEDIA_ADMIN)) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    $category = $this->facade->getLoader()->getCategoryById($id);
    if (!$category instanceof \App\DB\Entity\MediaLibrary\MediaCategory) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    // Deactivated files count too: they would be deleted with their category.
    if ($this->facade->getLoader()->hasAssets($category)) {
      $responseCode = Response::HTTP_CONFLICT;

      return;
    }

    $this->facade->getProcessor()->deleteCategory($category);
    $responseCode = Response::HTTP_NO_CONTENT;
  }

  #[\Override]
  public function mediaAssetsGet(
    string $accept_language,
    int $limit,
    ?string $cursor,
    ?string $category_id,
    ?string $file_type,
    ?string $flavor,
    ?string $search,
    string $sort_by,
    string $sort_order,
    ?string $flavors,
    int &$responseCode,
    array &$responseHeaders,
  ): ErrorResponse|MediaAssetsListResponse|null {
    $ip = $this->request_stack->getCurrentRequest()?->getClientIp() ?? 'unknown';
    $rate_limit = $this->checkIpRateLimit($ip, $this->mediaLibraryBurstLimiter);
    if (null === $rate_limit) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return null;
    }

    $this->addRateLimitHeaders($responseHeaders, $rate_limit);

    $db_file_type = $file_type ? $this->convertToDbFileType($file_type) : null;

    if (null !== $search && null === SearchQuery::words($search)) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return SearchQuery::invalidQueryResponse('search');
    }

    $flavor_list = null !== $flavors && '' !== trim($flavors)
      ? array_values(array_filter(array_map('trim', explode(',', $flavors))))
      : [];

    if ([] !== $flavor_list) {
      $offset = $this->decodeCursorToOffset($cursor);
      $assets = $this->facade->getLoader()->getAssetsRankedByFlavors(
        $limit,
        $offset,
        $category_id,
        $db_file_type,
        $flavor,
        $search,
        $sort_by,
        $sort_order,
        $flavor_list,
      );
      $response = $this->facade->getResponseManager()->createAssetsResponse($assets, $limit, $offset);
    } else {
      $cursor_data = 'name' === $sort_by ? $this->decodeNameKeysetCursor($cursor) : $this->decodeKeysetCursor($cursor);
      if (null === $cursor_data && null !== $cursor && '' !== $cursor) {
        $responseCode = Response::HTTP_BAD_REQUEST;

        return null;
      }

      $assets = $this->facade->getLoader()->getAssetsPaginatedKeyset(
        $limit,
        $category_id,
        $db_file_type,
        $flavor,
        $search,
        $sort_by,
        $sort_order,
        $cursor_data['value'] ?? null,
        $cursor_data['id'] ?? null
      );
      $response = $this->facade->getResponseManager()->createAssetsKeysetResponse($assets, $limit, $sort_by);
    }

    $responseCode = Response::HTTP_OK;
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function mediaAssetsPost(
    UploadedFile $file,
    string $name,
    string $category_id,
    array $flavors,
    string $accept_language,
    ?string $description,
    ?string $author,
    int &$responseCode,
    array &$responseHeaders,
  ): ?MediaAssetResponse {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User || !$user->hasRole(User::ROLE_MEDIA_ADMIN)) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    $category = $this->facade->getLoader()->getCategoryById($category_id);
    if (!$category instanceof \App\DB\Entity\MediaLibrary\MediaCategory) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $name = trim($name);
    $file_mime_type = $file->getMimeType() ?? '';
    $validation_errors = [
      ...$this->facade->getRequestValidator()->validateAssetTexts($name, $author),
      ...$this->facade->getRequestValidator()->validateFile($file, $file_mime_type),
    ];
    $extension = MediaLibraryRequestValidator::EXTENSIONS[$file_mime_type] ?? null;
    if ([] !== $validation_errors || null === $extension) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return null;
    }

    $file_type = str_starts_with($file_mime_type, 'audio/') ? DbMediaFileType::SOUND : DbMediaFileType::IMAGE;

    $flavor_entities = $this->loadFlavors($flavors);
    if (null === $flavor_entities) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return null;
    }
    $asset = $this->facade->getProcessor()->createAsset(
      $name,
      $description,
      $category,
      $flavor_entities,
      $file_type,
      $file,
      $extension,
      $author
    );

    $responseCode = Response::HTTP_CREATED;
    $response = $this->facade->getResponseManager()->createAssetResponse($asset);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function mediaAssetsIdGet(
    string $id,
    string $accept_language,
    int &$responseCode,
    array &$responseHeaders,
  ): ?MediaAssetResponse {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    $asset = $this->loadAssetFor($user, $id);
    if (!$asset instanceof MediaAsset) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $responseCode = Response::HTTP_OK;
    $response = $this->facade->getResponseManager()->createAssetResponse($asset, $user);
    $this->facade->getResponseManager()->addResponseHashToHeaders($responseHeaders, $response);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function mediaAssetsIdDownloadGet(
    string $id,
    int &$responseCode,
    array &$responseHeaders,
  ): array|object|null {
    $asset = $this->loadAssetFor($this->facade->getAuthenticationManager()->getAuthenticatedUser(), $id);
    if (!$asset instanceof MediaAsset) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $file = $this->facade->getResponseManager()->getAssetFile($asset);
    if (null === $file) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $this->facade->getProcessor()->incrementDownloads($asset);

    // Content-Disposition rejects slashes and backslashes, and names like "Yes/No" contain them.
    $filename = str_replace(['/', '\\'], '_', $asset->getName()).'.'.$asset->getExtension();
    $fallback = $asset->getId().'.'.$asset->getExtension();
    $response = new BinaryFileResponse($file);
    $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename, $fallback);
    if ('svg' === $asset->getExtension()) {
      // An SVG can carry script: a client that renders it despite the attachment must not run it in the site's origin.
      $response->headers->set('Content-Security-Policy', ProtectedProjectFiles::SVG_CSP);
    }

    return $response;
  }

  #[\Override]
  public function mediaAssetsIdPatch(
    string $id,
    MediaAssetUpdateRequest $media_asset_update_request,
    string $accept_language,
    int &$responseCode,
    array &$responseHeaders,
  ): ?MediaAssetResponse {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User || !$user->hasRole(User::ROLE_MEDIA_ADMIN)) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return null;
    }

    $asset = $this->facade->getLoader()->getAssetById($id);
    if (!$asset instanceof MediaAsset) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $category = null;
    $category_id = $media_asset_update_request->getCategoryId();
    if (null !== $category_id && '' !== $category_id) {
      $category = $this->facade->getLoader()->getCategoryById($category_id);
      if (!$category instanceof \App\DB\Entity\MediaLibrary\MediaCategory) {
        $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

        return null;
      }
    }

    $flavors = null;
    $flavor_names = $media_asset_update_request->getFlavors();
    if (null !== $flavor_names) {
      $flavors = $this->loadFlavors($flavor_names);
      if (null === $flavors) {
        $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

        return null;
      }
    }

    $name = $media_asset_update_request->getName();
    $name = null === $name ? null : trim($name);
    $author = $media_asset_update_request->getAuthor();
    if ([] !== $this->facade->getRequestValidator()->validateAssetTexts($name, $author)) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return null;
    }

    $this->facade->getProcessor()->updateAsset(
      $asset,
      $name,
      $media_asset_update_request->getDescription(),
      $category,
      $flavors,
      $author,
      $media_asset_update_request->isActive()
    );

    $responseCode = Response::HTTP_OK;
    $response = $this->facade->getResponseManager()->createAssetResponse($asset);
    $this->facade->getResponseManager()->addContentLanguageToHeaders($responseHeaders);

    return $response;
  }

  #[\Override]
  public function mediaAssetsIdDelete(
    string $id,
    string $accept_language,
    int &$responseCode,
    array &$responseHeaders,
  ): void {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User || !$user->hasRole(User::ROLE_MEDIA_ADMIN)) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    $asset = $this->facade->getLoader()->getAssetById($id);
    if (!$asset instanceof MediaAsset) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    $this->facade->getProcessor()->deleteAsset($asset);
    $responseCode = Response::HTTP_NO_CONTENT;
  }

  /**
   * A deactivated file is gone for everyone but the media admins, who can activate it again.
   */
  private function loadAssetFor(?User $user, string $id): ?MediaAsset
  {
    $asset = $this->facade->getLoader()->getAssetById($id);

    return true === $asset?->getActive() || true === $user?->hasRole(User::ROLE_MEDIA_ADMIN) ? $asset : null;
  }

  private function convertToDbFileType(string $apiType): ?DbMediaFileType
  {
    return match ($apiType) {
      'IMAGE' => DbMediaFileType::IMAGE,
      'SOUND' => DbMediaFileType::SOUND,
      default => null,
    };
  }

  /**
   * @param array<string> $flavor_names
   *
   * @return array<Flavor>|null null when any flavor name does not exist
   */
  private function loadFlavors(array $flavor_names): ?array
  {
    $flavors = [];
    foreach ($flavor_names as $name) {
      $flavor = $this->flavor_repository->findOneBy(['name' => $name]);
      if (!$flavor instanceof Flavor) {
        return null;
      }
      $flavors[] = $flavor;
    }

    return $flavors;
  }

  /**
   * A name may contain the "|" separator or be empty, so the id is what follows the last "|".
   *
   * @return array{value: string, id: string}|null
   */
  private function decodeNameKeysetCursor(?string $cursor): ?array
  {
    $decoded = base64_decode($cursor ?? '', true);
    if (false === $decoded) {
      return null;
    }

    $separator = strrpos($decoded, '|');
    if (false === $separator || $separator === strlen($decoded) - 1) {
      return null;
    }

    return ['value' => substr($decoded, 0, $separator), 'id' => substr($decoded, $separator + 1)];
  }
}
