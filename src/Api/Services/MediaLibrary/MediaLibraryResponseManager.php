<?php

declare(strict_types=1);

namespace App\Api\Services\MediaLibrary;

use App\Api\Services\Base\AbstractResponseManager;
use App\Api\Traits\CursorPaginationTrait;
use App\Api\Traits\KeysetCursorTrait;
use App\DB\Entity\MediaLibrary\MediaAsset;
use App\DB\Entity\MediaLibrary\MediaCategory;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\MediaLibrary\MediaAssetRepository;
use App\Storage\Images\ImageVariantUrlBuilder;
use OpenAPI\Server\Model\MediaAssetResponse;
use OpenAPI\Server\Model\MediaAssetsListResponse;
use OpenAPI\Server\Model\MediaCategoriesListResponse;
use OpenAPI\Server\Model\MediaCategoryDetailResponse;
use OpenAPI\Server\Model\MediaCategoryResponse;
use OpenAPI\Server\Service\SerializerInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class MediaLibraryResponseManager extends AbstractResponseManager
{
  use CursorPaginationTrait;
  use KeysetCursorTrait;

  public function __construct(
    private readonly TranslatorInterface $request_translator,
    SerializerInterface $serializer,
    \Psr\Cache\CacheItemPoolInterface $cache,
    private readonly MediaLibraryApiLoader $loader,
    private readonly MediaAssetRepository $asset_repository,
    private readonly ImageVariantUrlBuilder $image_variant_url_builder,
    private readonly UrlGeneratorInterface $url_generator,
  ) {
    parent::__construct($request_translator, $serializer, $cache);
  }

  /**
   * Without a locale the texts follow the request (the `hl` cookie or Accept-Language, see LocaleEventListener), not
   * the trait's `en` fallback. sanitizeLocale() is skipped on purpose so the request translator's resolved locale is
   * used directly.
   */
  #[\Override]
  public function trans(string $id, array $parameter = [], ?string $locale = null): string
  {
    return $this->request_translator->trans($id, $parameter, 'catroweb', $locale);
  }

  /** For the Content-Language header. */
  #[\Override]
  public function getLocale(): string
  {
    return $this->request_translator->getLocale();
  }

  public function createCategoriesResponse(array $categories, int $limit, ?string $cursor): MediaCategoriesListResponse
  {
    $has_more = count($categories) > $limit;
    if ($has_more) {
      array_pop($categories);
    }

    $category_responses = array_map(
      $this->createCategoryResponse(...),
      $categories
    );

    $next_cursor = null;
    if ($has_more && [] !== $categories) {
      $last = end($categories);
      $next_cursor = base64_encode((string) $last->getId());
    }

    return new MediaCategoriesListResponse([
      'data' => $category_responses,
      'next_cursor' => $next_cursor,
      'has_more' => $has_more,
    ]);
  }

  public function createCategoryResponse(MediaCategory $category): MediaCategoryResponse
  {
    return new MediaCategoryResponse([
      'id' => $category->getId(),
      'name' => $this->trans($category->getName()),
      'description' => $this->translateCategoryDescription($category),
      'priority' => $category->getPriority(),
    ]);
  }

  /**
   * Keyset cursor response for categories ordered by priority ASC, id ASC.
   */
  public function createCategoriesKeysetResponse(array $categories, int $limit): MediaCategoriesListResponse
  {
    $has_more = count($categories) > $limit;
    if ($has_more) {
      array_pop($categories);
    }

    $category_responses = array_map(
      $this->createCategoryResponse(...),
      $categories
    );

    $next_cursor = null;
    if ($has_more && [] !== $categories) {
      /** @var MediaCategory $last */
      $last = end($categories);
      $next_cursor = $this->encodeIntKeysetCursor($last->getPriority(), $last->getId());
    }

    return new MediaCategoriesListResponse([
      'data' => $category_responses,
      'next_cursor' => $next_cursor,
      'has_more' => $has_more,
    ]);
  }

  /**
   * Keyset cursor response for assets.
   */
  public function createAssetsKeysetResponse(array $assets, int $limit, string $sort_by): MediaAssetsListResponse
  {
    $has_more = count($assets) > $limit;
    if ($has_more) {
      array_pop($assets);
    }

    $asset_responses = array_map(
      fn (MediaAsset $asset): MediaAssetResponse => $this->createAssetResponse($asset),
      $assets
    );

    $next_cursor = null;
    if ($has_more && [] !== $assets) {
      /** @var MediaAsset $last */
      $last = end($assets);
      $sort_value = match ($sort_by) {
        'name' => $last->getName(),
        'downloads' => (string) $last->getDownloads(),
        'updated_at' => $last->getUpdatedAt()?->format('Y-m-d\TH:i:s.uP') ?? '',
        default => $last->getCreatedAt()?->format('Y-m-d\TH:i:s.uP') ?? '',
      };
      $next_cursor = $this->encodeKeysetCursor($sort_value, $last->getId());
    }

    return new MediaAssetsListResponse([
      'data' => $asset_responses,
      'next_cursor' => $next_cursor,
      'has_more' => $has_more,
    ]);
  }

  /**
   * Keyset cursor response for category detail (assets within a category).
   */
  public function createCategoryDetailKeysetResponse(MediaCategory $category, array $assets, int $limit): MediaCategoryDetailResponse
  {
    $has_more = count($assets) > $limit;
    if ($has_more) {
      array_pop($assets);
    }

    $asset_responses = array_map(
      fn (MediaAsset $asset): MediaAssetResponse => $this->createAssetResponse($asset),
      $assets
    );

    $next_cursor = null;
    if ($has_more && [] !== $assets) {
      /** @var MediaAsset $last */
      $last = end($assets);
      $sort_value = $last->getCreatedAt()?->format('Y-m-d\TH:i:s.uP') ?? '';
      $next_cursor = $this->encodeKeysetCursor($sort_value, $last->getId());
    }

    return new MediaCategoryDetailResponse([
      'id' => $category->getId(),
      'name' => $this->trans($category->getName()),
      'description' => $this->translateCategoryDescription($category),
      'priority' => $category->getPriority(),
      'created_at' => $category->getCreatedAt(),
      'updated_at' => $category->getUpdatedAt(),
      'data' => $asset_responses,
      'next_cursor' => $next_cursor,
      'has_more' => $has_more,
    ]);
  }

  public function createCategoryDetailResponse(MediaCategory $category, array $assets, int $limit, int $current_offset = 0): MediaCategoryDetailResponse
  {
    $has_more = count($assets) > $limit;
    if ($has_more) {
      array_pop($assets);
    }

    $asset_responses = array_map(
      fn (MediaAsset $asset): MediaAssetResponse => $this->createAssetResponse($asset),
      $assets
    );

    $next_cursor = $has_more ? $this->encodeCursorFromOffset($current_offset, count($assets)) : null;

    return new MediaCategoryDetailResponse([
      'id' => $category->getId(),
      'name' => $this->trans($category->getName()),
      'description' => $this->translateCategoryDescription($category),
      'priority' => $category->getPriority(),
      'created_at' => $category->getCreatedAt(),
      'updated_at' => $category->getUpdatedAt(),
      'data' => $asset_responses,
      'next_cursor' => $next_cursor,
      'has_more' => $has_more,
    ]);
  }

  public function createAssetsResponse(array $assets, int $limit, int $current_offset = 0): MediaAssetsListResponse
  {
    $has_more = count($assets) > $limit;
    if ($has_more) {
      array_pop($assets);
    }

    $asset_responses = array_map(
      fn (MediaAsset $asset): MediaAssetResponse => $this->createAssetResponse($asset),
      $assets
    );

    $next_cursor = $has_more ? $this->encodeCursorFromOffset($current_offset, count($assets)) : null;

    return new MediaAssetsListResponse([
      'data' => $asset_responses,
      'next_cursor' => $next_cursor,
      'has_more' => $has_more,
    ]);
  }

  public function createAssetResponse(MediaAsset $asset, ?User $user = null): MediaAssetResponse
  {
    $download_url = $this->url_generator->generate(
      'open_api_server_mediaLibrary_mediaassetsiddownloadget',
      ['id' => $asset->getId()],
      UrlGeneratorInterface::ABSOLUTE_URL
    );

    $thumbnail = null;
    if ($asset->isImage()) {
      $thumbnail = $this->image_variant_url_builder->build(
        $this->asset_repository->getThumbnailDir(),
        $this->asset_repository->getThumbnailPublicPath(),
        $asset->getId(),
      );
    }

    // Calculate file size
    $size = null;
    try {
      $file_path = $this->asset_repository->getFilePath($asset->getId(), $asset->getExtension());
      if (file_exists($file_path)) {
        $size = filesize($file_path);
      }
    } catch (\Exception) {
      // If file doesn't exist or can't be accessed, size remains null
    }

    $category = $asset->getCategory();

    return new MediaAssetResponse([
      'id' => $asset->getId(),
      'name' => $asset->getName(),
      'description' => $asset->getDescription(),
      'category_id' => $category?->getId(),
      'category_name' => null !== $category ? $this->trans($category->getName()) : null,
      'file_type' => $this->convertFileType($asset->getFileType()),
      'extension' => $asset->getExtension(),
      'size' => $size,
      'author' => $asset->getAuthor(),
      'downloads' => $asset->getDownloads(),
      'active' => $asset->getActive(),
      'flavors' => array_map(fn ($flavor) => $flavor->getName(), $asset->getFlavors()->toArray()),
      'download_url' => $download_url,
      'thumbnail' => $thumbnail,
      'created_at' => $asset->getCreatedAt(),
      'updated_at' => $asset->getUpdatedAt(),
    ]);
  }

  public function getAssetFile(MediaAsset $asset): ?File
  {
    $path = $this->asset_repository->getFilePath($asset->getId(), $asset->getExtension());
    if (!is_file($path)) {
      return null;
    }

    return new File($path);
  }

  /**
   * @param MediaCategory[] $categories
   */
  public function createLibraryOverviewResponse(
    array $categories,
    int $limit,
    ?string $cursor,
    int $assets_per_category,
    ?\App\DB\Entity\MediaLibrary\MediaFileType $file_type,
    ?string $flavor,
    ?string $search = null,
  ): \OpenAPI\Server\Model\MediaLibraryResponse {
    $search = null !== $search ? trim($search) : null;
    if ('' === $search) {
      $search = null;
    }

    $current_offset = 0;
    if (null === $search) {
      $has_more = count($categories) > $limit;
      if ($has_more) {
        array_pop($categories);
      }

      $category_previews = array_map(
        function (MediaCategory $category) use ($assets_per_category, $file_type, $flavor): \OpenAPI\Server\Model\MediaLibraryCategoryPreview {
          // Get preview assets for this category
          $preview_assets = $this->loader->getAssets(
            $assets_per_category,
            0,
            $category->getId(),
            $file_type,
            $flavor,
            null,
            'created_at',
            'DESC'
          );

          $total_assets = $this->loader->countAssets($category->getId(), $file_type, $flavor, null);

          $preview_responses = array_map(
            fn (MediaAsset $asset): MediaAssetResponse => $this->createAssetResponse($asset),
            $preview_assets
          );

          return new \OpenAPI\Server\Model\MediaLibraryCategoryPreview([
            'id' => $category->getId(),
            'name' => $this->trans($category->getName()),
            'description' => $this->translateCategoryDescription($category),
            'priority' => $category->getPriority(),
            'assets_count' => $total_assets,
            'preview_assets' => $preview_responses,
            'category_matched' => false,
          ]);
        },
        $categories
      );
    } else {
      // Search uses in-memory filtering — must stay offset-based
      $current_offset = $this->decodeCursorToOffset($cursor);
      $category_previews = [];
      foreach ($categories as $category) {
        $translated_name = $this->trans($category->getName());
        $translated_description = $this->translateCategoryDescription($category) ?? '';
        // The names are translated, so case has to be ignored in every script, not only in ASCII. Case folding rather
        // than lowercasing: mb_strtolower() turns a word-final Σ into ς, so "ΜΟΥΣ" would not match "Μουσική".
        $search_folded = mb_convert_case($search, MB_CASE_FOLD, 'UTF-8');
        $name_match = str_contains(mb_convert_case($translated_name, MB_CASE_FOLD, 'UTF-8'), $search_folded);
        $desc_match = '' !== $translated_description && str_contains(mb_convert_case($translated_description, MB_CASE_FOLD, 'UTF-8'), $search_folded);

        $asset_search = ($name_match || $desc_match) ? null : $search;

        $preview_assets = $this->loader->getAssets(
          $assets_per_category,
          0,
          $category->getId(),
          $file_type,
          $flavor,
          $asset_search,
          'created_at',
          'DESC'
        );

        $total_assets = $this->loader->countAssets($category->getId(), $file_type, $flavor, $asset_search);
        if (0 === $total_assets && !$name_match && !$desc_match) {
          continue;
        }

        $preview_responses = array_map(
          fn (MediaAsset $asset): MediaAssetResponse => $this->createAssetResponse($asset),
          $preview_assets
        );

        $category_previews[] = new \OpenAPI\Server\Model\MediaLibraryCategoryPreview([
          'id' => $category->getId(),
          'name' => $translated_name,
          'description' => '' !== $translated_description ? $translated_description : null,
          'priority' => $category->getPriority(),
          'assets_count' => $total_assets,
          'preview_assets' => $preview_responses,
          'category_matched' => $name_match || $desc_match,
        ]);
      }

      $category_previews = array_slice($category_previews, $current_offset, $limit + 1);
      $has_more = count($category_previews) > $limit;
      if ($has_more) {
        array_pop($category_previews);
      }
    }

    $next_cursor = null;
    if ($has_more && [] !== $category_previews) {
      if (null === $search && [] !== $categories) {
        /** @var MediaCategory $last_cat */
        $last_cat = end($categories);
        $next_cursor = $this->encodeIntKeysetCursor($last_cat->getPriority(), $last_cat->getId());
      } else {
        // Search path uses in-memory filtering — must stay offset-based
        $next_cursor = $this->encodeCursorFromOffset($current_offset, count($category_previews));
      }
    }

    return new \OpenAPI\Server\Model\MediaLibraryResponse([
      'data' => $category_previews,
      'next_cursor' => $next_cursor,
      'has_more' => $has_more,
    ]);
  }

  private function convertFileType(\App\DB\Entity\MediaLibrary\MediaFileType $file_type): string
  {
    return $file_type->value;
  }

  private function translateCategoryDescription(MediaCategory $category): ?string
  {
    $description = $category->getDescription();

    return null !== $description && '' !== $description ? $this->trans($description) : null;
  }
}
