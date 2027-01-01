<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Application\Controller\Base;

use App\Api\Services\Followers\FollowersApiLoader;
use App\Api\Services\Utility\UtilityApiLoader;
use App\Api\Services\Utility\UtilityResponseManager;
use App\Application\Controller\Base\IndexController;
use App\Application\Locale\LocaleEventListener;
use App\DB\Entity\System\MaintenanceInformation;
use App\DB\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * @internal
 */
#[CoversClass(IndexController::class)]
final class IndexControllerTest extends TestCase
{
  private const string TRANSLATIONS_DIR = __DIR__.'/../../../../../translations/';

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

  public function testIndexPassesHasFollowingForSignedInUser(): void
  {
    $request = Request::create('/');
    $request_stack = new RequestStack([$request]);

    $loader = $this->createStub(UtilityApiLoader::class);
    $loader->method('getActiveBannersKeyset')->willReturn([]);

    $user = $this->createStub(User::class);
    $followers_loader = $this->createMock(FollowersApiLoader::class);
    $followers_loader->expects($this->once())->method('countFollowing')->with($user)->willReturn(2);

    $twig = $this->createMock(Environment::class);
    $twig->expects($this->once())
      ->method('render')
      ->with(
        'Index/IndexPage.html.twig',
        $this->callback(static fn (array $context): bool => true === ($context['has_following'] ?? null)),
      )
      ->willReturn('')
    ;

    $controller = new IndexController(
      $this->createStub(EntityManagerInterface::class),
      $this->createStub(TranslatorInterface::class),
      $loader,
      $this->createStub(UtilityResponseManager::class),
      $request_stack,
      new ParameterBag(['defaultFlavor' => 'pocketcode']),
      $followers_loader,
    );
    $token_storage = new TokenStorage();
    $token_storage->setToken(new UsernamePasswordToken($user, 'main'));
    $container = new Container();
    $container->set('twig', $twig);
    $container->set('security.token_storage', $token_storage);
    $controller->setContainer($container);

    $controller->index();
  }

  #[DataProvider('provideLocales')]
  public function testMaintenanceBannerTranslatesTheAdditionalInformationLine(string $locale): void
  {
    $translator = new Translator($locale);
    $translator->addLoader('yaml', new YamlFileLoader());
    $translator->addResource('yaml', self::TRANSLATIONS_DIR."catroweb.{$locale}.yaml", $locale, 'catroweb');

    $line = $this->getAdditionalInfo($translator, 'Back at noon');

    $this->assertNotNull($line);
    $this->assertStringContainsString('Back at noon', $line);
    $this->assertNotSame('Back at noon', $line, 'The label is missing');
    $this->assertStringNotContainsString('maintenanceinformations.', $line);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function provideLocales(): iterable
  {
    foreach (glob(self::TRANSLATIONS_DIR.'catroweb.*.yaml') ?: [] as $file) {
      $locale = substr(basename($file, '.yaml'), strlen('catroweb.'));
      yield $locale => [$locale];
    }
  }

  public function testMaintenanceBannerHasNoAdditionalInformationLineWithoutText(): void
  {
    $this->assertNull($this->getAdditionalInfo($this->createStub(TranslatorInterface::class), null));
    $this->assertNull($this->getAdditionalInfo($this->createStub(TranslatorInterface::class), ''));
  }

  public function testClosingAMaintenanceBannerHidesItForTheSession(): void
  {
    $request = Request::create('/maintenance/close/1', 'POST');
    $request->setSession(new Session(new MockArraySessionStorage()));

    $response = $this->createMaintenanceController($this->createStub(TranslatorInterface::class))
      ->closeMaintenanceView($request, '1')
    ;

    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($request->getSession()->has('1'));
  }

  #[DataProvider('provideForeignSessionKeys')]
  public function testClosingAMaintenanceBannerKeepsOtherSessionData(string $view_id): void
  {
    $request = Request::create('/maintenance/close/'.$view_id, 'POST');
    $session = new Session(new MockArraySessionStorage());
    $session->set($view_id, ['kept']);
    $request->setSession($session);

    $response = $this->createMaintenanceController($this->createStub(TranslatorInterface::class))
      ->closeMaintenanceView($request, $view_id)
    ;

    $this->assertSame(404, $response->getStatusCode());
    $this->assertSame(['kept'], $session->get($view_id));
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function provideForeignSessionKeys(): iterable
  {
    yield 'viewed projects' => ['viewed'];
    yield 'web login' => ['_security_main'];
    yield 'number with a suffix' => ['1a'];
  }

  private function getAdditionalInfo(TranslatorInterface $translator, ?string $text): ?string
  {
    $info = $this->createStub(MaintenanceInformation::class);
    $info->method('isActive')->willReturn(true);
    $info->method('getId')->willReturn(1);
    $info->method('getLtmAdditionalInformation')->willReturn($text);

    $repository = $this->createStub(EntityRepository::class);
    $repository->method('findAll')->willReturn([$info]);
    $entity_manager = $this->createStub(EntityManagerInterface::class);
    $entity_manager->method('getRepository')->willReturn($repository);

    $controller = $this->createMaintenanceController($translator, $entity_manager);
    $request = Request::create('/maintenance/list');
    $request->setSession(new Session(new MockArraySessionStorage()));

    $banners = json_decode((string) $controller->getMaintenanceInformation($request)->getContent(), true, 512, JSON_THROW_ON_ERROR);

    return $banners[0]['additional_info'];
  }

  private function createMaintenanceController(TranslatorInterface $translator, ?EntityManagerInterface $entity_manager = null): IndexController
  {
    return new IndexController(
      $entity_manager ?? $this->createStub(EntityManagerInterface::class),
      $translator,
      $this->createStub(UtilityApiLoader::class),
      $this->createStub(UtilityResponseManager::class),
      new RequestStack(),
      new ParameterBag(),
    );
  }
}
