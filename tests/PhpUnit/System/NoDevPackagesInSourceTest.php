<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Production installs without dev packages, so a class from one of them is only missing there: every other test passes.
 *
 * @internal
 */
#[CoversNothing]
class NoDevPackagesInSourceTest extends TestCase
{
  private const string ROOT = __DIR__.'/../../..';

  public function testSourceUsesNoClassOfADevPackage(): void
  {
    $lock = json_decode((string) file_get_contents(self::ROOT.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $dev_namespaces = $this->namespaces($lock['packages-dev']);
    $this->assertNotEmpty($dev_namespaces);
    // Namespace prefix => is it a dev package? A prefix that both kinds share counts as production.
    $prefixes = array_fill_keys($this->namespaces($lock['packages']), false)
      + array_fill_keys($dev_namespaces, true)
      // PHPUnit's packages use a classmap, so the lock file doesn't name their namespaces.
      + ['PHPUnit\\' => true, 'SebastianBergmann\\' => true];

    $found = [];
    /** @var \SplFileInfo $file */
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
      // The Behat contexts are only loaded in the test environment.
      if ('php' !== $file->getExtension() || str_contains($file->getPathname(), '/src/System/Testing/')) {
        continue;
      }
      foreach (\PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
        if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && $this->isDevClass(ltrim($token->text, '\\'), $prefixes)) {
          $found[] = $file->getFilename().':'.$token->line.' '.$token->text;
        }
      }
    }

    $this->assertSame([], $found);
  }

  /**
   * @param array<string, bool> $prefixes
   */
  private function isDevClass(string $class, array $prefixes): bool
  {
    // The longest matching prefix wins, as in Composer's autoloader.
    for ($end = strrpos($class, '\\'); false !== $end; $end = strrpos(substr($class, 0, $end), '\\')) {
      $prefix = substr($class, 0, $end + 1);
      if (isset($prefixes[$prefix])) {
        return $prefixes[$prefix];
      }
    }

    return false;
  }

  /**
   * @param list<array{autoload?: array<string, array<string, mixed>>}> $packages
   *
   * @return list<string>
   */
  private function namespaces(array $packages): array
  {
    $namespaces = [];
    foreach ($packages as $package) {
      foreach (['psr-4', 'psr-0'] as $type) {
        foreach (array_keys($package['autoload'][$type] ?? []) as $namespace) {
          $namespaces[] = rtrim($namespace, '\\').'\\';
        }
      }
    }

    return $namespaces;
  }
}
