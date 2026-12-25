<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Controller\Base;

use App\Api\Services\Utility\UtilityApiLoader;
use App\Api\Services\Utility\UtilityResponseManager;
use App\Application\Controller\Base\IndexController;
use App\Application\Locale\LocaleEventListener;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * @internal
 */
#[CoversClass(IndexController::class)]
final class IndexControllerTest extends TestCase
{
  public function testBannersUseTheVisitorsOwnLocale(): void
  {
    $request = Request::create('/');
    $request->setLocale('de_DE');
    $request->attributes->set(LocaleEventListener::VISITOR_LOCALE, 'de_AT');
    $request_stack = new RequestStack([$request]);

    $loader = $this->createMock(UtilityApiLoader::class);
    $loader->expects($this->once())->method('getActiveBannersKeyset')->with(1, null, null, 'pocketcode', 'de_AT')->willReturn([]);
    $twig = $this->createStub(Environment::class);
    $twig->method('render')->willReturn('');

    $controller = new IndexController(
      $this->createStub(EntityManagerInterface::class),
      $this->createStub(TranslatorInterface::class),
      $loader,
      $this->createStub(UtilityResponseManager::class),
      $request_stack,
      new ParameterBag(['defaultFlavor' => 'pocketcode']),
    );
    $container = new Container();
    $container->set('twig', $twig);
    $container->set('security.token_storage', new TokenStorage());
    $controller->setContainer($container);

    $controller->index();
  }
}
