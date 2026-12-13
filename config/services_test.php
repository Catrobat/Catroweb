<?php

declare(strict_types=1);

use App\Docs\Search\DocsEmbedder;
use App\Project\CodeView\CodeViewTranslation;
use App\Project\Scratch\Converter\ScratchFetcher;
use App\Project\Scratch\ScratchSearch;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\System\Testing\FakeDocsEmbedder;
use App\System\Testing\FakeLibreTranslateApi;
use App\System\Testing\FakeScratchFetcher;
use App\System\Testing\FakeScratchSearch;
use App\Translation\LibreTranslateApi;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
  $parameters = $containerConfigurator->parameters();

  $parameters->set('catrobat.code_export.dir', '%kernel.project_dir%/tests/TestData/CodeExport');
  $parameters->set('catrobat.user_docs.dir', '%kernel.project_dir%/tests/TestData/Docs/');
  $parameters->set('catrobat.code_view.dir', '%catrobat.pubdir%resources_test/code-view/');
  $parameters->set('catrobat.file.extract.dir', '%catrobat.pubdir%resources_test/extract/');
  $parameters->set('catrobat.file.extract.path', 'resources_test/extract/');
  $parameters->set('catrobat.file.storage.dir', '%catrobat.pubdir%resources_test/projects/');
  $parameters->set('catrobat.hidden_images.dir', '%catrobat.pubdir%resources_test/hidden-project-images/');
  $parameters->set('catrobat.screenshot.dir', '%catrobat.pubdir%resources_test/screenshots/');
  $parameters->set('catrobat.screenshot.path', 'resources_test/screenshots/');
  $parameters->set('catrobat.thumbnail.dir', '%catrobat.pubdir%resources_test/thumbnails/');
  $parameters->set('catrobat.thumbnail.path', 'resources_test/thumbnails/');
  $parameters->set('catrobat.featuredimage.dir', '%catrobat.pubdir%resources_test/featured/');
  $parameters->set('catrobat.featuredimage.path', 'resources_test/featured/');
  $parameters->set('catrobat.media.dir', '%catrobat.pubdir%resources_test/media/');
  $parameters->set('catrobat.media.path', 'resources_test/media/');
  $parameters->set('catrobat.tests.upld-dwnld-dir', 'tests/TestData/UploadDownloadTemp');
  $parameters->set('catrobat.testreports.behat', 'tests/TestReports/Behat/');
  $parameters->set('catrobat.testreports.screenshot', 'tests/TestReports/TestScreenshots/');

  $services = $containerConfigurator->services();

  $services->defaults()
    ->autowire()
    ->autoconfigure()
    ->public()
  ;

  // Overwrite services to ensure testability
  $services->set(LibreTranslateApi::class, FakeLibreTranslateApi::class);
  // Deterministic vectors instead of the model, so the tests cover the hybrid docs search.
  $services->set(DocsEmbedder::class, FakeDocsEmbedder::class);
  // A job and its status poll run in different kernels, even with the synchronous test transport.
  $services->set(CodeViewTranslation::class)->arg('$cache', service('cache.code_view_translation_test'));
  // Never ask the real Scratch API. Imports come from offline fixtures; search has no cache, so one
  // scenario's results can't leak into the next.
  $services->set(ScratchFetcher::class, FakeScratchFetcher::class);
  $services->set(ScratchSearch::class, FakeScratchSearch::class)->arg('$cache', inline_service(NullAdapter::class));

  // Load additional test-only services:
  $services->load('App\System\Testing\Behat\Context\\', __DIR__.'/../src/System/Testing/Behat/Context/*');
  $services->set(ProjectDataFixtures::class);
  $services->set(UserDataFixtures::class);
};
