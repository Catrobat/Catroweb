<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
  $containerConfigurator->extension('doctrine', [
    'dbal' => null,
    // Symfony 8.2's ArrayAdapter deep-clones every stored value (in PHP, unless ext-deepclone is loaded).
    // Doctrine's default metadata cache in tests is such an adapter and is refilled on every kernel boot,
    // which made the API Behat suites 5-20x slower under Xdebug coverage. A filesystem pool stores
    // natively serialized metadata and survives kernel reboots.
    'orm' => [
      'metadata_cache_driver' => ['type' => 'pool', 'pool' => 'doctrine.test_metadata_cache_pool'],
    ],
  ]);
  $containerConfigurator->extension('framework', [
    'cache' => ['pools' => ['doctrine.test_metadata_cache_pool' => ['adapter' => 'cache.adapter.filesystem']]],
  ]);
};
