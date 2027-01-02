<?php

// Docker sets BEHAT_BASE_URL and BEHAT_CHROME_API_URL (docker/Dockerfile); locally the defaults apply.

use App\System\Testing\Behat\Context\ApiContext;
use App\System\Testing\Behat\Context\CatrowebBrowserContext;
use App\System\Testing\Behat\Context\DataFixturesContext;
use App\System\Testing\Behat\Context\RefreshEnvironmentContext;
use App\System\Testing\Behat\Context\SanitizerContext;
use Behat\Config\Config;
use Behat\Config\Extension;
use Behat\Config\Filter\TagFilter;
use Behat\Config\Formatter\ProgressFormatter;
use Behat\Config\GherkinOptions;
use Behat\Config\Profile;
use Behat\Config\Suite;
use Behat\MinkExtension\ServiceContainer\MinkExtension;
use DMore\ChromeExtension\Behat\ServiceContainer\ChromeExtension;
use DVDoug\Behat\CodeCoverage\Extension as CodeCoverageExtension;
use FriendsOfBehat\SymfonyExtension\ServiceContainer\SymfonyExtension;

return (new Config())
  ->withProfile((new Profile('default'))
    ->withFormatter(new ProgressFormatter())
    ->withGherkinOptions((new GherkinOptions())
      ->withFilter(new TagFilter('~@disabled&&~@wip&&~@external')))
    ->withExtension(new Extension(SymfonyExtension::class, [
      'kernel' => [
        'environment' => 'test',
        'class' => 'App\Kernel',
      ],
    ]))
    ->withExtension(new Extension(ChromeExtension::class))
    ->withExtension(new Extension(MinkExtension::class, [
      'browser_name' => 'chrome',
      'base_url' => getenv('BEHAT_BASE_URL') ?: 'http://localhost/index_test.php/',
      'sessions' => [
        'default' => [
          'chrome' => [
            'api_url' => getenv('BEHAT_CHROME_API_URL') ?: 'http://localhost:9222',
            'download_behavior' => 'allow',
            'download_path' => 'tests/TestData/UploadDownloadTemp',
            'socket_timeout' => 90,
            'dom_wait_timeout' => 15000,
          ],
        ],
      ],
    ]))
    ->withExtension(new Extension(CodeCoverageExtension::class, [
      'filter' => [
        'include' => [
          'directories' => [
            'src' => null,
          ],
        ],
      ],
      'reports' => [
        'clover' => [
          'target' => 'tests/TestReports/CoverageReports/Behat/coverage.xml',
        ],
      ],
    ]))
    ->withSuite((new Suite('api-authentication'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class,
        CatrowebBrowserContext::class
      )
      ->withPaths('tests/BehatFeatures/api/authentication'))
    ->withSuite((new Suite('api-comments'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/api/comments'))
    ->withSuite((new Suite('api-sanitizer'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class,
        SanitizerContext::class
      )
      ->withPaths('tests/BehatFeatures/api/sanitizer'))
    ->withSuite((new Suite('api-docs'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/api/docs'))
    ->withSuite((new Suite('api-moderation'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/api/moderation'))
    ->withSuite((new Suite('api-media-library'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class,
        CatrowebBrowserContext::class
      )
      ->withPaths('tests/BehatFeatures/api/media-library'))
    ->withSuite((new Suite('api-projects'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class,
        CatrowebBrowserContext::class
      )
      ->withPaths('tests/BehatFeatures/api/projects'))
    ->withSuite((new Suite('api-projects-get'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class,
        CatrowebBrowserContext::class
      )
      ->withPaths(
        'tests/BehatFeatures/api/projects/GET_project_id',
        'tests/BehatFeatures/api/projects/GET_project_id_catrobat',
        'tests/BehatFeatures/api/projects/GET_docs_reference_bricks_type_projects',
        'tests/BehatFeatures/api/projects/GET_project_id_code_statistics',
        'tests/BehatFeatures/api/projects/GET_project_id_recommendations',
        'tests/BehatFeatures/api/projects/GET_projects',
        'tests/BehatFeatures/api/projects/GET_projects_categories',
        'tests/BehatFeatures/api/projects/GET_projects_extensions',
        'tests/BehatFeatures/api/projects/GET_projects_featured',
        'tests/BehatFeatures/api/projects/GET_projects_search',
        'tests/BehatFeatures/api/projects/GET_projects_tags',
        'tests/BehatFeatures/api/projects/GET_project_id_remix_graph',
        'tests/BehatFeatures/api/projects/GET_projects_user',
        'tests/BehatFeatures/api/projects/GET_projects_user_id'
      ))
    ->withSuite((new Suite('api-projects-write'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class,
        CatrowebBrowserContext::class
      )
      ->withPaths(
        'tests/BehatFeatures/api/projects/POST_projects',
        'tests/BehatFeatures/api/projects/POST_projects_scratch',
        'tests/BehatFeatures/api/projects/POST_projects_uploads',
        'tests/BehatFeatures/api/projects/DELETE_project_id',
        'tests/BehatFeatures/api/projects/PUT_project_id',
        'tests/BehatFeatures/api/projects/reactions',
        'tests/BehatFeatures/api/projects/flavor_use_extension.feature'
      ))
    ->withSuite((new Suite('api-user'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class,
        CatrowebBrowserContext::class
      )
      ->withPaths('tests/BehatFeatures/api/user'))
    ->withSuite((new Suite('api-notifications'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class,
        CatrowebBrowserContext::class
      )
      ->withPaths('tests/BehatFeatures/api/notifications'))
    ->withSuite((new Suite('api-achievements'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/api/achievements'))
    ->withSuite((new Suite('api-utility'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class,
        CatrowebBrowserContext::class
      )
      ->withPaths('tests/BehatFeatures/api/utility'))
    ->withSuite((new Suite('api-translation'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/api/translation'))
    ->withSuite((new Suite('api-studio'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/api/studio'))
    ->withSuite((new Suite('api-search'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/api/search'))
    ->withSuite((new Suite('api-followers'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/api/followers'))
    ->withSuite((new Suite('web-visual'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class
      )
      ->withPaths('tests/BehatFeatures/web/visual'))
    ->withSuite((new Suite('web-achievements'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/achievements'))
    ->withSuite((new Suite('web-admin'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/admin'))
    ->withSuite((new Suite('web-admin-1'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths(
        'tests/BehatFeatures/web/admin/projects_overview.feature',
        'tests/BehatFeatures/web/admin/featured_programs.feature',
        'tests/BehatFeatures/web/admin/approve_projects.feature',
        'tests/BehatFeatures/web/admin/login_basics.feature',
        'tests/BehatFeatures/web/admin/moderation_queue.feature',
        'tests/BehatFeatures/web/admin/search_fields.feature',
        'tests/BehatFeatures/web/admin/server_maintenance.feature',
        'tests/BehatFeatures/web/admin/studios_overview.feature'
      ))
    ->withSuite((new Suite('web-admin-2'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths(
        'tests/BehatFeatures/web/admin/broadcast_notification.feature',
        'tests/BehatFeatures/web/admin/db_updater',
        'tests/BehatFeatures/web/admin/example_programs.feature',
        'tests/BehatFeatures/web/admin/feature_flag.feature',
        'tests/BehatFeatures/web/admin/mail_preview.feature',
        'tests/BehatFeatures/web/admin/maintenance_information.feature',
        'tests/BehatFeatures/web/admin/media_library_assets.feature',
        'tests/BehatFeatures/web/admin/media_library_categories.feature',
        'tests/BehatFeatures/web/admin/scoped_admin_roles.feature',
        'tests/BehatFeatures/web/admin/survey.feature',
        'tests/BehatFeatures/web/admin/upload_project.feature',
        'tests/BehatFeatures/web/admin/users_users.feature'
      ))
    ->withSuite((new Suite('web-authentication'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/authentication'))
    ->withSuite((new Suite('web-code'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths(
        'tests/BehatFeatures/web/code-statistics',
        'tests/BehatFeatures/web/code-view'
      ))
    ->withSuite((new Suite('web-comments'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/comments'))
    ->withSuite((new Suite('web-docs'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class
      )
      ->withPaths('tests/BehatFeatures/web/docs'))
    ->withSuite((new Suite('web-general'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/general'))
    ->withSuite((new Suite('web-media-library'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/media-library'))
    ->withSuite((new Suite('web-notifications'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/notifications'))
    ->withSuite((new Suite('web-profile'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/profile'))
    ->withSuite((new Suite('web-profile-1'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths(
        'tests/BehatFeatures/web/profile/profile_edit.feature',
        'tests/BehatFeatures/web/profile/profile.feature',
        'tests/BehatFeatures/web/profile/profile_image.feature',
        'tests/BehatFeatures/web/profile/profile_data_export.feature',
        'tests/BehatFeatures/web/profile/password_refresh_sessions.feature',
        'tests/BehatFeatures/web/profile/profile_user_projects_paging.feature'
      ))
    ->withSuite((new Suite('web-profile-2'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths(
        'tests/BehatFeatures/web/profile/follow.feature',
        'tests/BehatFeatures/web/profile/follower_pagination.feature',
        'tests/BehatFeatures/web/profile/profile_user_projects.feature',
        'tests/BehatFeatures/web/profile/profile_verification.feature',
        'tests/BehatFeatures/web/profile/profile_verify_account.feature',
        'tests/BehatFeatures/web/profile/profile_suspended.feature',
        'tests/BehatFeatures/web/profile/many_follower.feature',
        'tests/BehatFeatures/web/profile/profile_studios.feature',
        'tests/BehatFeatures/web/profile/profile_liked_projects.feature'
      ))
    ->withSuite((new Suite('web-project'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/project'))
    ->withSuite((new Suite('web-project-details'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/project-details'))
    ->withSuite((new Suite('web-project-list'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/project-list'))
    ->withSuite((new Suite('web-reactions'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/reactions'))
    ->withSuite((new Suite('web-recommendations'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/recommendations'))
    ->withSuite((new Suite('web-remix-system'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/remix-system'))
    ->withSuite((new Suite('web-scratch-integration'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/scratch-integration'))
    ->withSuite((new Suite('web-search'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/search'))
    ->withSuite((new Suite('web-studio'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/studio'))
    ->withSuite((new Suite('web-top-bar'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/top-bar'))
    ->withSuite((new Suite('web-translation'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/translation'))
    ->withSuite((new Suite('web-reports'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/reports'))
    ->withSuite((new Suite('web-system'))
      ->withContexts(
        RefreshEnvironmentContext::class,
        DataFixturesContext::class,
        CatrowebBrowserContext::class,
        ApiContext::class
      )
      ->withPaths('tests/BehatFeatures/web/system')))
;
