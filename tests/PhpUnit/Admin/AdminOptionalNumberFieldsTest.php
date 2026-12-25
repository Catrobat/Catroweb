<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Admin;

use App\Admin\FeaturedBannerAdmin;
use App\Admin\MediaLibrary\MediaAssetAdmin;
use App\DB\Entity\FeaturedBanner;
use App\DB\Entity\MediaLibrary\MediaAsset;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(FeaturedBannerAdmin::class)]
#[CoversClass(MediaAssetAdmin::class)]
final class AdminOptionalNumberFieldsTest extends KernelTestCase
{
  public function testClearingFeaturedBannerPriorityDefaultsToZero(): void
  {
    $admin = self::getContainer()->get('admin.block.featured.banners');
    $this->assertInstanceOf(FeaturedBannerAdmin::class, $admin);

    $banner = new FeaturedBanner();
    $banner->setPriority(5);
    $admin->setSubject($banner);

    $form = $admin->getForm();
    $form->setData($banner);
    $form->submit(['priority' => ''], false);

    $this->assertSame(0, $banner->getPriority());
  }

  public function testClearingMediaAssetDownloadsDefaultsToZero(): void
  {
    $admin = self::getContainer()->get('admin.media_library.asset');
    $this->assertInstanceOf(MediaAssetAdmin::class, $admin);

    $asset = new MediaAsset();
    $asset->setDownloads(12);
    $admin->setSubject($asset);

    $form = $admin->getForm();
    $form->setData($asset);
    $form->submit(['downloads' => ''], false);

    $this->assertSame(0, $asset->getDownloads());
  }
}
