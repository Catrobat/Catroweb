<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Admin\System\Maintenance;

use App\Admin\System\Maintenance\MaintenanceController;
use App\Admin\System\Maintenance\RemovableMemory;
use App\Admin\System\Maintenance\SystemHealthService;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[CoversClass(MaintenanceController::class)]
class MaintenanceControllerTest extends TestCase
{
  private Filesystem $filesystem;

  private string $temp_dir;

  private MaintenanceController $controller;

  #[\Override]
  protected function setUp(): void
  {
    $this->filesystem = new Filesystem();
    $this->temp_dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'catroweb_maint_test_'.bin2hex(random_bytes(6)).DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($this->temp_dir);

    $this->controller = new MaintenanceController(
      $this->createStub(KernelInterface::class),
      $this->temp_dir,
      $this->createStub(SystemHealthService::class),
    );
  }

  #[\Override]
  protected function tearDown(): void
  {
    if ($this->filesystem->exists($this->temp_dir)) {
      $this->filesystem->remove($this->temp_dir);
    }
  }

  public function testGetDirSizeReturnsZeroForNonExistentDirectory(): void
  {
    $reflection = new \ReflectionClass(MaintenanceController::class);
    $method = $reflection->getMethod('get_dir_size');

    $size = $method->invoke($this->controller, $this->temp_dir.'does_not_exist');
    Assert::assertSame(0, $size);
  }

  public function testGetDirSizeCalculatesExactSizeAndExcludesHiddenFiles(): void
  {
    $sub_dir = $this->temp_dir.'sub'.DIRECTORY_SEPARATOR;
    $this->filesystem->mkdir($sub_dir);

    file_put_contents($this->temp_dir.'file1.txt', '12345'); // 5 bytes
    file_put_contents($sub_dir.'file2.txt', '1234567890'); // 10 bytes
    file_put_contents($this->temp_dir.'.hidden', 'should_be_ignored'); // dotfile

    $reflection = new \ReflectionClass(MaintenanceController::class);
    $method = $reflection->getMethod('get_dir_size');

    $size = $method->invoke($this->controller, $this->temp_dir);
    Assert::assertSame(15, $size);
  }

  public function testGetDirSizeFiltersByExtension(): void
  {
    file_put_contents($this->temp_dir.'prog1.catrobat', '123456'); // 6 bytes
    file_put_contents($this->temp_dir.'prog2.catrobat', '1234'); // 4 bytes
    file_put_contents($this->temp_dir.'prog3.zip', '9999999999'); // 10 bytes (different extension)

    $reflection = new \ReflectionClass(MaintenanceController::class);
    $method = $reflection->getMethod('get_dir_size');

    $size = $method->invoke($this->controller, $this->temp_dir, ['catrobat']);
    Assert::assertSame(10, $size);

    // Also support extension with leading dot
    $sizeWithDot = $method->invoke($this->controller, $this->temp_dir, ['.catrobat']);
    Assert::assertSame(10, $sizeWithDot);
  }

  public function testGetSymbolByQuantityFormatsBytes(): void
  {
    $reflection = new \ReflectionClass(MaintenanceController::class);
    $method = $reflection->getMethod('getSymbolByQuantity');

    Assert::assertSame('0.00 B', $method->invoke($this->controller, 0));
    Assert::assertSame('0.00 B', $method->invoke($this->controller, -10));
    Assert::assertSame('500.00 B', $method->invoke($this->controller, 500));
    Assert::assertSame('1.00 KiB', $method->invoke($this->controller, 1_024));
    Assert::assertSame('1.00 MiB', $method->invoke($this->controller, 1_048_576));
    Assert::assertSame('1.50 GiB', $method->invoke($this->controller, 1_610_612_736));
  }

  public function testSetSizeOfObjectSetsRawAndFormattedSize(): void
  {
    file_put_contents($this->temp_dir.'data.bin', str_repeat('A', 2_048));

    $rm = new RemovableMemory('Test', 'Description');

    $reflection = new \ReflectionClass(MaintenanceController::class);
    $method = $reflection->getMethod('setSizeOfObject');
    $method->invoke($this->controller, $rm, $this->temp_dir);

    Assert::assertSame(2_048, $rm->getSizeRaw());
    Assert::assertSame('2.00 KiB', $rm->getSize());
  }
}
