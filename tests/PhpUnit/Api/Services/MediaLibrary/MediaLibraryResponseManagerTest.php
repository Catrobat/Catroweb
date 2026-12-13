<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\MediaLibrary;

use App\Api\Services\MediaLibrary\MediaLibraryApiLoader;
use App\Api\Services\MediaLibrary\MediaLibraryResponseManager;
use App\DB\Entity\MediaLibrary\MediaCategory;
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
  public function testSearchWithoutAMatchSkipsTheCategory(): void
  {
    $response = $this->createResponseManager('Животные')
      ->createLibraryOverviewResponse([$this->createCategory()], 10, null, 4, null, null, 'музыка')
    ;

    $this->assertSame([], $response->getData());
  }

  private function createResponseManager(string $translated_name): MediaLibraryResponseManager
  {
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnCallback(
      static fn (string $id): string => 'media_library.category.animals' === $id ? $translated_name : $id
    );
    $loader = $this->createStub(MediaLibraryApiLoader::class);
    $loader->method('getAssets')->willReturn([]);
    $loader->method('countAssets')->willReturn(0);

    return new MediaLibraryResponseManager(
      $translator,
      $this->createStub(SerializerInterface::class),
      $this->createStub(CacheItemPoolInterface::class),
      $loader,
      $this->createStub(MediaAssetRepository::class),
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
