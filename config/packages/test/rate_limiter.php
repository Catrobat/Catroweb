<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
  $containerConfigurator->extension('framework', [
    'rate_limiter' => [
      'report_burst' => [
        'policy' => 'no_limit',
      ],
      'report_daily' => [
        'policy' => 'no_limit',
      ],
      'comment_burst' => [
        'policy' => 'no_limit',
      ],
      'comment_daily' => [
        'policy' => 'no_limit',
      ],
      'reaction_burst' => [
        'policy' => 'no_limit',
      ],
      'follow_burst' => [
        'policy' => 'no_limit',
      ],
      'appeal_daily' => [
        'policy' => 'no_limit',
      ],
      'upload_daily' => [
        'policy' => 'no_limit',
      ],
      'scratch_open_burst' => [
        'policy' => 'no_limit',
      ],
      'scratch_upstream_search_burst' => [
        'policy' => 'no_limit',
      ],
      'scratch_convert_burst' => [
        'policy' => 'no_limit',
      ],
      'scratch_convert_daily' => [
        'policy' => 'no_limit',
      ],
      'auth_burst' => [
        'policy' => 'no_limit',
      ],
      'restore_credentials_burst' => [
        'policy' => 'no_limit',
      ],
      'login_local' => [
        'policy' => 'no_limit',
      ],
      'login_global' => [
        'policy' => 'no_limit',
      ],
      'registration_attempt_burst' => [
        'policy' => 'no_limit',
      ],
      'registration_burst' => [
        'policy' => 'no_limit',
      ],
      'password_reset_burst' => [
        'policy' => 'no_limit',
      ],
      'account_change_burst' => [
        'policy' => 'no_limit',
      ],
      'email_change_daily' => [
        'policy' => 'no_limit',
      ],
      'search_burst' => [
        'policy' => 'no_limit',
      ],
      'docs_search_burst' => [
        'policy' => 'no_limit',
      ],
      'search_scratch_burst' => [
        'policy' => 'no_limit',
      ],
      'translation_burst' => [
        'policy' => 'no_limit',
      ],
      'translation_global' => [
        'policy' => 'no_limit',
      ],
      'code_translation_global' => [
        'policy' => 'no_limit',
      ],
      'studio_invite_redeem_burst' => [
        'policy' => 'no_limit',
      ],
      'studio_create_daily' => [
        'policy' => 'no_limit',
      ],
      'studio_comment_daily' => [
        'policy' => 'no_limit',
      ],
      'studio_join_burst' => [
        'policy' => 'no_limit',
      ],
      'studio_project_add_burst' => [
        'policy' => 'no_limit',
      ],
    ],
  ]);
};
