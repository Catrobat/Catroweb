<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\DBUpdater;

use App\Project\ProjectDeduplicationService;
use App\System\Commands\DBUpdater\MigrateAssetsToContentAddressableStoreCommand;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[CoversClass(MigrateAssetsToContentAddressableStoreCommand::class)]
final class MigrateAssetsToContentAddressableStoreCommandTest extends KernelTestCase
{
  private string $extractDir;

  #[\Override]
  protected function setUp(): void
  {
    $this->extractDir = sys_get_temp_dir().'/cas-migrate-test-'.bin2hex(random_bytes(4)).'/';
    mkdir($this->extractDir, 0o777, true);
  }

  #[\Override]
  protected function tearDown(): void
  {
    new Filesystem()->remove($this->extractDir);
    parent::tearDown();
  }

  public function testDryRunClampsNegativeOptionsRespectsLimitAndCountsWithoutOrderByError(): void
  {
    self::bootKernel();
    $container = self::getContainer();

    $em = $container->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);

    $projects = $container->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);

    $p1 = $projects->insertProject(['name' => 'cas1 '.uniqid()]);
    $p2 = $projects->insertProject(['name' => 'cas2 '.uniqid()]);
    $em->flush();

    $filesystem = new Filesystem();
    $filesystem->mkdir($this->extractDir.$p1->getId());
    $filesystem->mkdir($this->extractDir.$p2->getId());

    $deduplication = $this->createStub(ProjectDeduplicationService::class);
    $deduplication->method('hasExistingMappings')->willReturn(false);

    $command = new MigrateAssetsToContentAddressableStoreCommand($em, $deduplication, new NullLogger(), $this->extractDir);
    $tester = new CommandTester($command);

    $exitCode = $tester->execute([
      '--dry-run' => true,
      '--batch-size' => '0',
      '--offset' => '-5',
      '--limit' => '1',
    ]);

    $this->assertSame(Command::SUCCESS, $exitCode);
    $this->assertStringContainsString('Processed: 1', $tester->getDisplay());
  }
}
