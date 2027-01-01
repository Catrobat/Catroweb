<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * @internal
 */
#[CoversNothing]
final class BehatSuiteCoverageTest extends TestCase
{
  #[Group('unit')]
  public function testEveryFeatureFileIsIncludedInCiBehatSuites(): void
  {
    $project_dir = dirname(__DIR__, 3);
    $workflow = Yaml::parseFile($project_dir.'/.github/workflows/tests.yaml');
    $this->assertIsArray($workflow);

    $jobs = $workflow['jobs'] ?? null;
    $this->assertIsArray($jobs);
    $tests_behat = $jobs['tests_behat'] ?? null;
    $this->assertIsArray($tests_behat);
    $strategy = $tests_behat['strategy'] ?? null;
    $this->assertIsArray($strategy);
    $matrix = $strategy['matrix'] ?? null;
    $this->assertIsArray($matrix);
    $test_suites = $matrix['testSuite'] ?? null;
    $this->assertIsArray($test_suites);

    $ci_suites = ['web-visual'];
    foreach ($test_suites as $entry) {
      $this->assertIsString($entry);
      foreach (preg_split('/\s+/', trim($entry)) ?: [] as $suite_name) {
        if ('' !== $suite_name) {
          $ci_suites[] = $suite_name;
        }
      }
    }

    $behat_config = file_get_contents($project_dir.'/behat.dist.php');
    $this->assertIsString($behat_config);

    $suite_paths = [];
    preg_match_all("/new Suite\\('([^']+)'\\).*?->withPaths\\((.*?)\\)\\)/s", $behat_config, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
      preg_match_all("/'([^']+)'/", $match[2], $path_matches);
      $suite_paths[$match[1]] = $path_matches[1];
    }

    $covered_features = [];
    foreach ($ci_suites as $suite) {
      $this->assertArrayHasKey($suite, $suite_paths, sprintf('Suite "%s" is missing from behat.dist.php', $suite));
      foreach ($suite_paths[$suite] as $relative_path) {
        $full_path = $project_dir.'/'.$relative_path;
        if (is_dir($full_path)) {
          $finder = (new Finder())->files()->name('*.feature')->in($full_path);
          foreach ($finder as $file) {
            $covered_features[str_replace('\\', '/', $file->getPathname())] = true;
          }
        } elseif (is_file($full_path)) {
          $covered_features[str_replace('\\', '/', $full_path)] = true;
        } else {
          $this->fail(sprintf('Suite "%s" references non-existent path "%s"', $suite, $relative_path));
        }
      }
    }

    $all_features = (new Finder())->files()->name('*.feature')->in($project_dir.'/tests/BehatFeatures');
    $missing = [];
    foreach ($all_features as $feature_file) {
      $path = str_replace('\\', '/', $feature_file->getPathname());
      if (!isset($covered_features[$path])) {
        $missing[] = substr($path, strlen(str_replace('\\', '/', $project_dir)) + 1);
      }
    }

    $this->assertSame([], $missing, 'Every .feature file must belong to a CI Behat suite.');
  }
}
