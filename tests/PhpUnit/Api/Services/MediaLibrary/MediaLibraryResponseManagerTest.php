<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\MediaLibrary;

use App\Api\Services\MediaLibrary\MediaLibraryApiLoader;
use App\Api\Services\MediaLibrary\MediaLibraryResponseManager;
use App\DB\Entity\MediaLibrary\MediaAsset;
use App\DB\Entity\MediaLibrary\MediaCategory;
use App\DB\Entity\MediaLibrary\MediaFileType;
use App\DB\EntityRepository\MediaLibrary\MediaAssetRepository;
use App\Storage\Images\ImageVariantUrlBuilder;
use OpenAPI\Server\Service\SerializerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(MediaLibraryResponseManager::class)]
final class MediaLibraryResponseManagerTest extends TestCase
{
  /**
   * Category names are shown translated, so the search has to ignore case in every script, like the SQL search on
   * asset names does.
   */
  #[Group('unit')]
  #[DataProvider('provideCategoryNamesAndSearches')]
  public function testSearchMatchesTranslatedCategoryNamesRegardlessOfCase(string $translated_name, string $search): void
  {
    $response = $this->createResponseManager($translated_name)
      ->createLibraryOverviewResponse([$this->createCategory()], 10, null, 4, null, null, $search)
    ;

    $data = $response->getData();
    $this->assertNotNull($data);
    $this->assertCount(1, $data);
    $this->assertSame($translated_name, $data[0]->getName());
    $this->assertTrue($data[0]->isCategoryMatched());
  }

  public static function provideCategoryNamesAndSearches(): \Generator
  {
    yield 'ASCII' => ['Animals', 'animals'];
    yield 'Cyrillic' => ['Животные', 'животные'];
    yield 'Greek' => ['Ζώα', 'ζώα'];
    yield 'Greek prefix ending in sigma' => ['Μουσική', 'ΜΟΥΣ'];
    yield 'German umlaut' => ['Äpfel und Bäume', 'äpfel'];
  }

  #[Group('unit')]
  public function testOverviewWithoutSearchDoesNotFlagTheCategoryAsMatched(): void
  {
    $response = $this->createResponseManager('Animals')
      ->createLibraryOverviewResponse([$this->createCategory()], 10, null, 4, null, null)
    ;

    $data = $response->getData();
    $this->assertNotNull($data);
    $this->assertCount(1, $data);
    $this->assertFalse($data[0]->isCategoryMatched());
  }

  #[Group('unit')]
  public function testSearchWithoutAMatchSkipsTheCategory(): void
  {
    $response = $this->createResponseManager('Животные')
      ->createLibraryOverviewResponse([$this->createCategory()], 10, null, 4, null, null, 'музыка')
    ;

    $this->assertSame([], $response->getData());
  }

  #[Group('unit')]
  public function testCreateAssetResponseHandlesNullAndAssignedCategory(): void
  {
    $manager = $this->createResponseManager('Animals');

    $asset_without_category = new MediaAsset();
    $asset_without_category->setId('asset-1');
    $asset_without_category->setName('Sprite');
    $asset_without_category->setExtension('png');
    $asset_without_category->setFileType(MediaFileType::IMAGE);

    $without_category_response = $manager->createAssetResponse($asset_without_category);
    $this->assertNull($without_category_response->getCategoryId());
    $this->assertNull($without_category_response->getCategoryName());

    $asset_with_category = new MediaAsset();
    $asset_with_category->setId('asset-2');
    $asset_with_category->setName('Lion');
    $asset_with_category->setExtension('png');
    $asset_with_category->setFileType(MediaFileType::IMAGE);
    $asset_with_category->setCategory($this->createCategory());

    $with_category_response = $manager->createAssetResponse($asset_with_category);
    $this->assertSame('category-1', $with_category_response->getCategoryId());
    $this->assertSame('Animals', $with_category_response->getCategoryName());
  }

  #[Group('unit')]
  #[DataProvider('provideCategoryDescriptions')]
  public function testCategoryDescriptionHandlesNullEmptyAndStringValues(?string $description, ?string $expected): void
  {
    $manager = $this->createResponseManager('Animals');
    $category = $this->createCategory();
    $category->setDescription($description);

    $this->assertSame($expected, $manager->createCategoryResponse($category)->getDescription());
    $this->assertSame($expected, $manager->createCategoryDetailResponse($category, [], 10)->getDescription());
    $this->assertSame($expected, $manager->createCategoryDetailKeysetResponse($category, [], 10)->getDescription());

    $overview = $manager->createLibraryOverviewResponse([$category], 10, null, 4, null, null);
    $data = $overview->getData();
    $this->assertNotNull($data);
    $this->assertSame($expected, $data[0]->getDescription());
  }

  public static function provideCategoryDescriptions(): \Generator
  {
    yield 'null' => [null, null];
    yield 'empty string' => ['', null];
    yield 'zero string' => ['0', '0'];
    yield 'translation key' => ['media_library.category.animals', 'Animals'];
  }

  #[Group('unit')]
  public function testTransDelegatesToRequestTranslatorWithoutEnFallback(): void
  {
    $translator = $this->createMock(TranslatorInterface::class);
    $translator->expects($this->once())
      ->method('trans')
      ->with('media_library.category.animals', [], 'catroweb', null)
      ->willReturn('Tiere')
    ;

    $manager = $this->createResponseManagerWithTranslator($translator);

    $this->assertSame('Tiere', $manager->createCategoryResponse($this->createCategory())->getName());
  }

  #[Group('unit')]
  public function testTransPassesExplicitLocaleDirectly(): void
  {
    $translator = $this->createMock(TranslatorInterface::class);
    $translator->expects($this->once())
      ->method('trans')
      ->with('media_library.file.play_sound', ['%name%' => 'Meow'], 'catroweb', 'eu_ES')
      ->willReturn('Erreproduzitu Meow')
    ;

    $manager = $this->createResponseManagerWithTranslator($translator);

    $this->assertSame('Erreproduzitu Meow', $manager->trans('media_library.file.play_sound', ['%name%' => 'Meow'], 'eu_ES'));
  }

  #[Group('unit')]
  public function testGetLocaleReturnsRequestTranslatorLocale(): void
  {
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('getLocale')->willReturn('eu_ES');

    $manager = $this->createResponseManagerWithTranslator($translator);

    $this->assertSame('eu_ES', $manager->getLocale());
  }

  private function createResponseManager(string $translated_name): MediaLibraryResponseManager
  {
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnCallback(
      static fn (string $id): string => 'media_library.category.animals' === $id ? $translated_name : $id
    );

    return $this->createResponseManagerWithTranslator($translator);
  }

  private function createResponseManagerWithTranslator(TranslatorInterface $translator): MediaLibraryResponseManager
  {
    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getAssets')->willReturn([]);
    $loader->method('countAssets')->willReturn(0);

    $asset_repository = $this->createStub(MediaAssetRepository::class);
    $asset_repository->method('getFilePath')->willReturn('/nonexistent/media/asset');

    return new MediaLibraryResponseManager(
      $translator,
      $this->createStub(SerializerInterface::class),
      $this->createStub(CacheItemPoolInterface::class),
      $loader,
      $asset_repository,
      $this->createStub(ImageVariantUrlBuilder::class),
      $this->createStub(UrlGeneratorInterface::class),
    );
  }

  private function createCategory(): MediaCategory
  {
    $category = new MediaCategory();
    $category->setId('category-1');
    $category->setName('media_library.category.animals');
    $category->setPriority(1);

    return $category;
  }
}
