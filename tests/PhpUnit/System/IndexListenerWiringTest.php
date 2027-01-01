<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System;

use App\Kernel;
use App\Utils\OutageTolerantObjectPersister;
use FOS\ElasticaBundle\Doctrine\Listener;
use FOS\ElasticaBundle\Persister\ObjectPersister;
use FOS\ElasticaBundle\Persister\PersisterRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The search index being down must not end a login, a registration or an upload (Kernel::process() wraps the
 * persister of every index listener), while fos:elastica:populate keeps the bundle's persister and fails loudly.
 *
 * @internal
 */
#[CoversClass(Kernel::class)]
final class IndexListenerWiringTest extends KernelTestCase
{
  #[DataProvider('indexes')]
  public function testTheListenerWritesThroughTheTolerantPersister(string $index): void
  {
    $listener = self::getContainer()->get('fos_elastica.listener.'.$index);
    $this->assertInstanceOf(Listener::class, $listener);

    $persister = new \ReflectionProperty(Listener::class, 'objectPersister')->getValue($listener);
    $this->assertInstanceOf(OutageTolerantObjectPersister::class, $persister);

    $registry = self::getContainer()->get('fos_elastica.persister_registry');
    $this->assertInstanceOf(PersisterRegistry::class, $registry);
    $inner = new \ReflectionProperty(OutageTolerantObjectPersister::class, 'inner')->getValue($persister);
    $this->assertSame($registry->getPersister($index), $inner);
  }

  #[DataProvider('indexes')]
  public function testThePopulateCommandKeepsTheBundlesPersister(string $index): void
  {
    $registry = self::getContainer()->get('fos_elastica.persister_registry');
    $this->assertInstanceOf(PersisterRegistry::class, $registry);

    $this->assertInstanceOf(ObjectPersister::class, $registry->getPersister($index));
  }

  /**
   * @return array<string, array{string}>
   */
  public static function indexes(): array
  {
    return ['projects' => ['app_program'], 'users' => ['app_user'], 'studios' => ['app_studio']];
  }

  public function testOnlyIndexListenersAreWrapped(): void
  {
    $container = new ContainerBuilder();
    $container->setDefinition('bugsnag', new Definition(\stdClass::class));
    $container->setDefinition('fos_elastica.listener.app_user', (new ChildDefinition('fos_elastica.listener.prototype.orm'))
      ->replaceArgument(0, new Reference('fos_elastica.object_persister.app_user')));
    $container->setDefinition('some.other.service', (new ChildDefinition('some.parent'))->replaceArgument(0, new Reference('some.dependency')));

    new Kernel('test', false)->process($container);

    $listener = $container->getDefinition('fos_elastica.listener.app_user');
    $wrapper = $container->getDefinition('fos_elastica.listener.app_user.outage_tolerant_persister');
    $this->assertEquals(new Reference('fos_elastica.listener.app_user.outage_tolerant_persister'), $listener->getArguments()['index_0']);
    $this->assertSame(OutageTolerantObjectPersister::class, $wrapper->getClass());
    $this->assertEquals(new Reference('fos_elastica.object_persister.app_user'), $wrapper->getArgument(0));
    $this->assertEquals(new Reference('some.dependency'), $container->getDefinition('some.other.service')->getArguments()['index_0']);
    $this->assertFalse($container->hasDefinition('some.other.service.outage_tolerant_persister'));
  }
}
