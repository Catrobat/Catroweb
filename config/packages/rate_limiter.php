<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
  $containerConfigurator->extension('framework', [
    'rate_limiter' => [
      'report_burst' => [
        'policy' => 'sliding_window',
        'limit' => 3,
        'interval' => '15 minutes',
      ],
      'report_daily' => [
        'policy' => 'sliding_window',
        'limit' => 10,
        'interval' => '24 hours',
      ],
      'comment_burst' => [
        'policy' => 'sliding_window',
        'limit' => 5,
        'interval' => '5 minutes',
      ],
      'comment_daily' => [
        'policy' => 'sliding_window',
        'limit' => 50,
        'interval' => '24 hours',
      ],
      'reaction_burst' => [
        'policy' => 'sliding_window',
        'limit' => 30,
        'interval' => '5 minutes',
      ],
      'follow_burst' => [
        'policy' => 'sliding_window',
        'limit' => 20,
        'interval' => '5 minutes',
      ],
      'appeal_daily' => [
        'policy' => 'sliding_window',
        'limit' => 3,
        'interval' => '24 hours',
      ],
      'upload_daily' => [
        'policy' => 'sliding_window',
        'limit' => 10,
        'interval' => '24 hours',
      ],
      // Every open of a Scratch import link asks Scratch's API, even when the copy on Share is current.
      'scratch_open_burst' => [
        'policy' => 'sliding_window',
        'limit' => 30,
        'interval' => '1 minute',
      ],
      // Calls we send to Scratch's search API (only searches not yet cached). Requests to our own type=scratch search
      // are limited by search_scratch_burst.
      'scratch_upstream_search_burst' => [
        'policy' => 'sliding_window',
        'limit' => 30,
        'interval' => '1 minute',
      ],
      // Converting a Scratch project downloads and renders all its assets: count only real conversions, not cache hits.
      'scratch_convert_burst' => [
        'policy' => 'sliding_window',
        'limit' => 5,
        'interval' => '15 minutes',
      ],
      'scratch_convert_daily' => [
        'policy' => 'sliding_window',
        'limit' => 20,
        'interval' => '24 hours',
      ],
      'auth_burst' => [
        'policy' => 'sliding_window',
        'limit' => 10,
        'interval' => '15 minutes',
      ],
      // Anonymous restore-credential and handoff calls per IP. A restore takes two; a school class behind one
      // address restores many tablets at once.
      'restore_credentials_burst' => [
        'policy' => 'sliding_window',
        'limit' => 60,
        'interval' => '15 minutes',
      ],
      // Password login (web form and app API): failed attempts per IP + username, and per IP across usernames.
      // Read by app.login_rate_limiter (config/services.php).
      'login_local' => [
        'policy' => 'sliding_window',
        'limit' => 5,
        'interval' => '1 minute',
      ],
      'login_global' => [
        'policy' => 'sliding_window',
        'limit' => 50,
        'interval' => '1 minute',
      ],
      // POST /api/users per IP: every attempt, dry runs included. Validation tells taken usernames and emails apart.
      // Room for a school class behind one address: a dry run, the registration and a few typos each.
      'registration_attempt_burst' => [
        'policy' => 'sliding_window',
        'limit' => 200,
        'interval' => '1 hour',
      ],
      // POST /api/users per IP: only attempts that pass validation. Failed captchas count, dry runs don't.
      'registration_burst' => [
        'policy' => 'sliding_window',
        'limit' => 30,
        'interval' => '1 hour',
      ],
      'password_reset_burst' => [
        'policy' => 'sliding_window',
        'limit' => 5,
        'interval' => '1 hour',
      ],
      // PATCH /api/users/me with a new username, email or password, per account. Counts every request.
      'account_change_burst' => [
        'policy' => 'sliding_window',
        'limit' => 10,
        'interval' => '15 minutes',
      ],
      // Every email change on PATCH /api/users/me sends a verification mail.
      'email_change_daily' => [
        'policy' => 'sliding_window',
        'limit' => 5,
        'interval' => '24 hours',
      ],
      'parent_portal_daily' => [
        'policy' => 'sliding_window',
        'limit' => 1,
        'interval' => '24 hours',
      ],
      'parent_portal_ip_daily' => [
        'policy' => 'sliding_window',
        'limit' => 10,
        'interval' => '24 hours',
      ],
      'search_burst' => [
        'policy' => 'sliding_window',
        'limit' => 30,
        'interval' => '1 minute',
      ],
      // Docs search (/api/docs/search): the search page sends one next to every search, so it has its own budget.
      'docs_search_burst' => [
        'policy' => 'sliding_window',
        'limit' => 30,
        'interval' => '1 minute',
      ],
      // Requests to our type=scratch search: the search page sends one next to every search, so it gets its own budget
      // instead of halving search_burst. Calls that actually reach Scratch are limited by scratch_upstream_search_burst.
      'search_scratch_burst' => [
        'policy' => 'sliding_window',
        'limit' => 30,
        'interval' => '1 minute',
      ],
      // Machine translation runs on our own LibreTranslate, on the web host's CPU. translation_burst: requests per
      // client IP (schools share one). translation_global: LibreTranslate calls site-wide (cache hits are free; a
      // project is up to 3 calls; the container itself takes 120 a minute). Comments are translated within the
      // request, so a few IPs can't hold the PHP workers; a project counts once per queued job, not per poll.
      'translation_burst' => [
        'policy' => 'sliding_window',
        'limit' => 30,
        'interval' => '1 minute',
      ],
      'translation_global' => [
        'policy' => 'sliding_window',
        'limit' => 100,
        'interval' => '1 minute',
      ],
      'code_translation_global' => [
        'policy' => 'sliding_window',
        'limit' => 32,
        'interval' => '1 minute',
      ],
      'studio_create_daily' => [
        'policy' => 'sliding_window',
        'limit' => 5,
        'interval' => '24 hours',
      ],
      'studio_invite_redeem_burst' => [
        'policy' => 'sliding_window',
        'limit' => 10,
        'interval' => '15 minutes',
      ],
      'studio_comment_burst' => [
        'policy' => 'sliding_window',
        'limit' => 10,
        'interval' => '5 minutes',
      ],
      'studio_comment_daily' => [
        'policy' => 'sliding_window',
        'limit' => 50,
        'interval' => '24 hours',
      ],
      // Join/leave cycles write a membership or join request each time. Every added project notifies every member: a
      // batch costs one token per project, so a full batch of 50 fits.
      'studio_join_burst' => [
        'policy' => 'sliding_window',
        'limit' => 10,
        'interval' => '15 minutes',
      ],
      'studio_project_add_burst' => [
        'policy' => 'sliding_window',
        'limit' => 100,
        'interval' => '1 hour',
      ],
      'notification_burst' => [
        'policy' => 'sliding_window',
        'limit' => 30,
        'interval' => '1 minute',
      ],
      'achievement_burst' => [
        'policy' => 'sliding_window',
        'limit' => 30,
        'interval' => '1 minute',
      ],
      'media_library_burst' => [
        'policy' => 'sliding_window',
        'limit' => 60,
        'interval' => '1 minute',
      ],
      'download_burst' => [
        'policy' => 'sliding_window',
        'limit' => 10,
        'interval' => '1 minute',
      ],
      'moderation_admin_burst' => [
        'policy' => 'sliding_window',
        'limit' => 60,
        'interval' => '1 minute',
      ],
      'data_export_daily' => [
        'policy' => 'sliding_window',
        'limit' => 3,
        'interval' => '24 hours',
      ],
    ],
  ]);
};
