<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Admin;

use App\Admin\MediaLibrary\MediaAssetAdmin;
use App\Api\Services\MediaLibrary\MediaLibraryRequestValidator;
use App\DB\Entity\MediaLibrary\MediaAsset;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(MediaAssetAdmin::class)]
#[Group('unit')]
final class MediaAssetAdminTest extends TestCase
{
  private string $dir;

  private MediaAssetAdmin $admin;

  #[\Override]
  protected function setUp(): void
  {
    $this->dir = sys_get_temp_dir().'/media_asset_admin_'.bin2hex(random_bytes(4)).'/';
    mkdir($this->dir);

    $this->admin = new MediaAssetAdmin();
    $this->admin->setRequestValidator(new MediaLibraryRequestValidator(Validation::createValidator(), $this->createStub(TranslatorInterface::class)));
  }

  #[\Override]
  protected function tearDown(): void
  {
    new Filesystem()->remove($this->dir);
  }

  #[DataProvider('provideFilesThatAreNoImage')]
  public function testAFileWhoseContentDoesNotMatchItsExtensionIsRejected(string $bytes, string $name): void
  {
    $violations = $this->validate($this->upload($bytes, $name));

    $this->assertCount(1, $violations);
    $this->assertStringStartsWith('Invalid file type - ', (string) $violations->get(0)->getMessage());
  }

  public static function provideFilesThatAreNoImage(): \Generator
  {
    yield 'MVG as PNG' => ["push graphic-context\nviewbox 0 0 64 64\nimage over 0,0 0,0 'text:/etc/passwd'\npop graphic-context\n", 'image.png'];
    yield 'PHP as JPEG' => ['<?php echo "hi";', 'image.jpg'];
  }

  public function testTheExtensionFollowsTheContentNotTheFileName(): void
  {
    $image = new \Imagick();
    $image->newImage(2, 2, new \ImagickPixel('red'), 'png');
    $file = $this->upload($image->getImageBlob(), 'image.php');
    $asset = new MediaAsset();
    $asset->setFile($file);

    $this->assertCount(0, $this->validate($file));
    $this->admin->prePersist($asset);

    $this->assertSame('png', $asset->getExtension());
  }

  public function testAnEditWithoutANewFileIsNotValidated(): void
  {
    $this->assertCount(0, $this->validate(null));
  }

  private function upload(string $bytes, string $name): UploadedFile
  {
    file_put_contents($this->dir.$name, $bytes);

    return new UploadedFile($this->dir.$name, $name, null, null, true);
  }

  private function validate(?UploadedFile $file): ConstraintViolationListInterface
  {
    return Validation::createValidator()->validate($file, new Callback($this->admin->validateUpload(...)));
  }
}
