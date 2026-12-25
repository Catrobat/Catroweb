<?php

declare(strict_types=1);

namespace App;

use App\System\Log\ExceptionReporter;
use App\System\Log\IgnoreLoginRequiredAccessDenied;
use App\System\Log\IgnoreManualSqlFailure;
use App\System\Log\IgnoreRetriedJobFailure;
use App\System\Log\MaskPersonalData;
use App\Utils\OutageTolerantObjectPersister;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel implements CompilerPassInterface
{
  use MicroKernelTrait;

  #[\Override]
  public function process(ContainerBuilder $container): void
  {
    // The Bugsnag bundle has no config option for custom callbacks.
    $container->getDefinition('bugsnag')
      ->addMethodCall('registerCallback', [new Reference(IgnoreLoginRequiredAccessDenied::class)])
      ->addMethodCall('registerCallback', [new Reference(IgnoreManualSqlFailure::class)])
      ->addMethodCall('registerCallback', [new Reference(IgnoreRetriedJobFailure::class)])
      ->addMethodCall('registerCallback', [new Reference(MaskPersonalData::class)])
    ;

    $this->makeIndexListenersTolerateOutages($container);
  }

  /**
   * The Doctrine listener of every index writes to Elasticsearch inside the request: without Elasticsearch a login,
   * a registration or an upload would fail. Only the listeners get the tolerant persister; fos:elastica:populate and
   * the reset keep the bundle's persisters, so a rebuild still fails loudly.
   */
  private function makeIndexListenersTolerateOutages(ContainerBuilder $container): void
  {
    foreach ($container->getDefinitions() as $id => $definition) {
      if (!$definition instanceof ChildDefinition || !str_starts_with($definition->getParent(), 'fos_elastica.listener.prototype.')) {
        continue;
      }

      // A child definition keeps its replaced arguments under "index_<n>" until the parent is resolved.
      $tolerant_id = $id.'.outage_tolerant_persister';
      $container->setDefinition($tolerant_id, new Definition(OutageTolerantObjectPersister::class, [$definition->getArguments()['index_0'], new Reference('logger'), new Reference(ExceptionReporter::class)]));
      $definition->replaceArgument(0, new Reference($tolerant_id));
    }
  }
}
