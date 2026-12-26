<?php

declare(strict_types=1);

namespace Deployer;

require 'recipe/symfony.php';
require 'contrib/slack.php';

// ---------------------------------------------------
// Configuration via environment variables
// ---------------------------------------------------

set('default_timeout', 6000);

// Project name and repository
set('application', getenv('APP_NAME') ?: 'Catroweb');
set('php_fpm_version', getenv('PHP_FPM_VERSION') ?: '8.5');

set('repository', getenv('DEPLOY_GIT') ?: 'https://github.com/Catrobat/Catroweb.git');
set('git_tty', false);

// Slack configuration
set('slack_webhook', getenv('SLACK_WEBHOOK') ?? '');
set('slack_text', 'Web-Team deploying `{{branch}}` to *{{target}}*');
set('slack_success_text', 'Deploy to *{{target}}* successful');
set('slack_success_color', '#4BB543');

// Symfony environment
set('symfony_env', 'prod');
set('writable_recursive', true);
set('http_user', 'www-data');
set('writable_mode', 'acl');
// Old releases are deleted after a successful deploy (deploy:cleanup), so they don't pile up.
set('keep_releases', 5);

// Shared directories
set('shared_dirs', [
  'var/log',
  'var/code-view', // code views made by the player's code export (App\Project\CodeView)
  'var/hidden-project-images', // screenshots and thumbnails of hidden projects (App\Storage\ScreenshotRepository)
  'var/sessions',
  'var/resumable_uploads', // project files arriving in chunks (App\Project\Upload); must survive a deploy mid-upload
  'public/resources',
  '.jwt',
]);

// Shared files between releases
add('shared_files', [
  '.env.prod.local',      // keep only production .env
  '.dkim/private.key',
]);

// Writable directories
set('writable_dirs', [
  'var/cache',
  'var/log',
  'var/code-view',
  'var/hidden-project-images',
  'var/sessions',
  'public/resources',
]);

// Tracked files a release must not ship, removed by deploy:clear_paths
set('clear_paths', [
  'public/index_test.php', // Behat's front controller: boots the app in the test environment
]);

// Symfony directories
set('bin_dir', 'bin');
set('var_dir', 'var');
set('web_dir', 'public');
set('public_dir', 'public');
set('allow_anonymous_stats', false);
// Hosts
$deployShare = getenv('DEPLOY_HOST') ?: '127.0.0.1';
$deployUser = getenv('DEPLOY_USER') ?: 'deploy';
$deployBranch = getenv('DEPLOY_BRANCH') ?: 'main';
host($deployShare)
  ->set('labels', ['stage' => 'share'])
  ->set('symfony_env', 'prod')
  ->set('branch', $deployBranch)
  ->set('deploy_path', '/var/www/share')
  ->set('remote_user', $deployUser)
;

// ---------------------------------------------------
// Tasks
// ---------------------------------------------------

// Manually define this task because deployer uses the old symfony structure with web instead of
// public. Change this when deployer gets updated.
task('install:assets', function () {
  run('{{bin/console}} assets:install --symlink --relative public');
});

// For such sudo commands to work, the server must allow those commands without a password
// change the sudoers file if needed!
task('restart:nginx', function () {
  run('sudo /usr/sbin/service nginx restart');
});

task('restart:php-fpm', function () {
  run('sudo /usr/sbin/service php{{php_fpm_version}}-fpm restart');
});

// Background workers (systemd, Catrobat/infrastructure host-config/systemd) pick up the new release: stop-workers asks
// each to exit after its current job, and systemd (Restart=always) starts it again from the new release. The signal
// is kept in the database (config/packages/cache.php), which every release shares.
task('restart:workers', function () {
  run('{{bin/console}} messenger:stop-workers');
});

// Before anything changes: without the workers, mail, follower notifications and code view exports would only queue.
task('check:workers', function () {
  $workers = ['mail', 'default', 'scratch', 'uploads', 'cleanup', 'scheduler_maintenance', 'scheduler_maintenance_slow'];
  // One by one: with several units, `systemctl is-active` succeeds when any of them runs.
  $units = implode(' ', array_map(static fn (string $worker): string => 'catroweb-worker@'.$worker, $workers));
  if (!test('(for unit in '.$units.'; do systemctl is-active --quiet "$unit" || exit 1; done)')) {
    throw new \RuntimeException('Not every background worker is running ('.$units.'): install and start them first (docs/operations/Background-Jobs.md)');
  }

  // ponytail: the translation worker only has to be enabled. Until a release with its queue is live it restarts in a
  // loop (unknown transport), so is-active would block the very deploy that adds the queue. Move it into $workers
  // once that release is out.
  if (!test('systemctl is-enabled --quiet catroweb-worker@translation')) {
    throw new \RuntimeException('The translation worker is not enabled: sudo systemctl enable --now catroweb-worker@translation (docs/operations/Background-Jobs.md)');
  }
});

// Sync nsfw-scanner sources to /opt/nsfw-scanner and rebuild the container only
// when the source files actually changed (model download is multi-minute). On
// first run after switching from raw `docker run` to compose, the legacy
// container is force-removed so compose can take over the `nsfw-scanner` name.
// Requires the deploy user to be in the `docker` group on the prod host and
// to own /opt/nsfw-scanner (e.g. chown -R deploy:deploy /opt/nsfw-scanner).
task('restart:nsfw-scanner', function () {
  $dst = '/opt/nsfw-scanner';
  if (!test("[ -d {$dst} ]")) {
    info('nsfw-scanner not installed on this host, skipping');

    return;
  }

  $src = '{{release_path}}/docker/nsfw-scanner';
  $hashCmd = "find %s -type f -exec sha256sum {} + | sort | sha256sum | cut -d' ' -f1";
  $srcHash = trim(run(sprintf($hashCmd, $src)));
  $dstHash = trim(run(sprintf($hashCmd, $dst)));

  if ($srcHash === $dstHash) {
    info('nsfw-scanner sources unchanged, skipping rebuild');

    return;
  }

  info('nsfw-scanner sources changed, rebuilding');
  // -rlt (not -a): skip owner/group preservation since the deploy user is not root
  run("rsync -rlt --delete {$src}/ {$dst}/");

  $composeProject = trim(run("docker inspect nsfw-scanner --format '{{index .Config.Labels \"com.docker.compose.project\"}}' 2>/dev/null || true"));
  if ('' === $composeProject) {
    info('Migrating nsfw-scanner from raw docker-run to docker compose');
    run('docker rm -f nsfw-scanner 2>/dev/null || true');
  }

  run("cd {$dst} && docker compose -f docker-compose.prod.yaml up -d --build");
});

task('install:yarn', function () {
  cd('{{release_path}}');
  run('mkdir -p .corepack-bin && corepack enable --install-directory=.corepack-bin');
  run('export PATH={{release_path}}/.corepack-bin:$PATH && corepack prepare yarn@4.12.0 --activate && yarn install --immutable');
});

task('deploy:encore', function () {
  cd('{{release_path}}');
  run('export PATH={{release_path}}/.corepack-bin:$PATH && yarn run prod');
});

task('deploy:player', function () {
  // Built by the deployment workflow's player job; nginx caches .js for a year, so every build gets its own folder
  // and player/index.html points at the current one. A failed player build must not block a release.
  $build = __DIR__.'/player/build/dist/js/webapp';
  if (!is_file($build.'/app.js')) {
    // Keep the live release's player and code export, so the player and the code view work as before.
    warning('No complete browser player build found, keeping the previous release\'s');
    if (has('previous_release')) {
      run('if [ -d {{previous_release}}/public/player ]; then cp -a {{previous_release}}/public/player {{release_path}}/public/; fi');
      run('if [ -d {{previous_release}}/var/code-export ]; then mkdir -p {{release_path}}/var && cp -a {{previous_release}}/var/code-export {{release_path}}/var/; fi');
    }

    return;
  }
  // TeaVM output order varies between builds; the build records a version of its source inputs instead.
  $version = trim((string) file_get_contents($build.'/version.txt'));
  if (1 !== preg_match('/^[0-9a-f]{12}$/D', $version)) {
    throw new \RuntimeException('Invalid browser player build version');
  }
  run("mkdir -p {{release_path}}/public/player/{$version}"); // rsync creates only the last path segment
  upload($build.'/', "{{release_path}}/public/player/{$version}/", ['options' => ['--exclude=WEB-INF', '--exclude=code-export']]);
  // The code view's export, which share runs with Node (App\Project\CodeView\CodeExportRunner): not web-served.
  upload($build.'/code-export/', '{{release_path}}/var/code-export/');
  // A meta refresh drops the #<project id>; the script keeps it.
  run('cp {{release_path}}/public/favicon.ico {{release_path}}/public/player/favicon.ico');
  run("printf '%s' '<!doctype html><script>location.replace(\"{$version}/index.html\" + location.hash)</script><meta http-equiv=\"refresh\" content=\"0; url={$version}/index.html\">' > {{release_path}}/public/player/index.html");
});

task('deploy:check-secrets', function () {
  cd('{{release_path}}');
  run('{{bin/php}} bin/console catrobat:check:secrets --env=prod --no-debug');
});

task('deploy:jwt', function () {
  cd('{{release_path}}');
  run('sh docker/app/init-jwt-config.sh');
});

task('update:achievements', function () {
  cd('{{release_path}}');
  run('bin/console catrobat:update:achievements');
});

task('update:tags', function () {
  cd('{{release_path}}');
  run('bin/console catrobat:update:tags');
});

task('update:extensions', function () {
  cd('{{release_path}}');
  run('bin/console catrobat:update:extensions');
});

task('update:flavors', function () {
  cd('{{release_path}}');
  run('bin/console catrobat:update:flavors');
});

// The user docs (user-docs/) of this release into the database, before it goes live
task('update:docs', function () {
  cd('{{release_path}}');
  run('bin/console catrobat:docs:sync');
});

task('update:special', function () {
  cd('{{release_path}}');
  run('bin/console catrobat:update:special');
});

// The user docs (user-docs/) without a full deploy (.github/workflows/docs-publish.yaml): a new copy in the live
// release, synced into the database, then swapped in. A full deploy ships user-docs/ with the release and syncs it
// itself, so the publish is done as soon as the live copy matches. It waits (up to ~30 min) while a deploy, also a
// manual one, holds the deploy lock, and holds the lock itself while it changes the release.
desc('Publish the user docs to the live release');
task('docs:publish', function () {
  // Not {{bin/console}}: that points at an unfinished release if a failed deploy left one behind.
  $console = 'cd {{current_path}} && {{bin/php}} bin/console --no-interaction';
  // Only a release from before the command (#7786) is a no-op; any other console failure fails the publish.
  $help = run("{$console} help catrobat:docs:sync 2>&1 >/dev/null; echo \"exit=\$?\"");
  if (!str_ends_with($help, 'exit=0')) {
    if (str_contains($help, 'Command "catrobat:docs:sync" is not defined')) {
      warning('The live release has no catrobat:docs:sync yet: nothing published, the next deploy ships the docs');

      return;
    }

    throw new \RuntimeException("bin/console failed in the live release:\n{$help}");
  }
  $hash = "cd %s && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1";
  $wanted = trim(runLocally(sprintf($hash, __DIR__.'/user-docs')));
  $waited = 0;
  for ($delay = 15;; $delay = min(2 * $delay, 300)) {
    if (trim(run(sprintf($hash, '{{current_path}}/user-docs').' 2>/dev/null || true')) === $wanted) {
      info('The live release already has these user docs');

      return;
    }
    if ('+locked' !== run('[ -f {{deploy_path}}/.dep/deploy.lock ] && echo +locked || echo docs:publish > {{deploy_path}}/.dep/deploy.lock')) {
      break;
    }
    if ($waited >= 1800) {
      throw new \RuntimeException('The deploy lock was held for more than 30 minutes; run the publish again later');
    }
    warning("A deploy holds the lock, retrying in {$delay}s");
    sleep($delay);
    $waited += $delay;
  }

  // Each version in its own folder; user-docs becomes a symlink to it, replaced atomically (mv -T renames over it).
  $version = 'user-docs.'.substr($wanted, 0, 12);
  $new = "{{current_path}}/{$version}";
  $swapped = false;
  try {
    run("rm -rf {$new}");
    // No -t/-p: files differ from the live ones in mtime only, and --link-dest hard-links only identical files.
    upload(__DIR__.'/user-docs/', "{$new}/", ['flags' => '-rlz', 'options' => ['--checksum', '--delete', '--link-dest=../user-docs/']]);
    run("{$console} catrobat:docs:sync {$new}"); // before the swap: a failed sync leaves the live copy, a rerun retries
    // The release's own folder from git becomes user-docs.git once (put back if the swap fails).
    $previous = trim(run(<<<SH
      cd {{current_path}}
      if [ -L user-docs ]; then prev=\$(readlink user-docs); elif [ -e user-docs ]; then mv user-docs user-docs.git && prev=user-docs.git; fi
      if ! { ln -sfn {$version} user-docs.link && mv -T user-docs.link user-docs; }; then
        [ "\$prev" != user-docs.git ] || mv -T user-docs.git user-docs
        exit 1
      fi
      echo "\$prev"
      SH));
    $swapped = true;
    // Keep the previous version: PHP-FPM's realpath cache (120 s per worker) may still resolve user-docs to it.
    // Older ones go.
    run("cd {{current_path}} && for d in user-docs.*; do case \"\$d\" in user-docs.link|{$version}|'{$previous}') ;; *) rm -rf \"\$d\" ;; esac; done");
  } finally {
    if (!$swapped) {
      run("rm -rf {$new} {{current_path}}/user-docs.link");
    }
    invoke('deploy:unlock');
  }
});

// A scheduled release (.github/workflows/scheduled_release.yaml) is a tag without a version bump in .env: the
// deployment workflow passes the tag's version, which goes into the release's .env before dump:env reads it.
task('deploy:version', function () {
  $version = getenv('DEPLOY_VERSION') ?: '';
  if ('' === $version) {
    return;
  }
  if (1 !== preg_match('/^\d+\.\d+\.\d+$/D', $version)) {
    throw new \RuntimeException("Invalid DEPLOY_VERSION: {$version}");
  }
  run("sed -i -E \"s/^APP_VERSION=.*/APP_VERSION='{$version}'/\" {{release_path}}/.env");
  info("APP_VERSION={$version}");
});

// dump the .env file as .env.local.php to speed up the loading of the env vars
task('dump:env', function () {
  cd('{{release_path}}');
  run('bin/console dotenv:dump prod');
});

// Smoke test: verify the health endpoint after deployment
task('smoke_test', function () {
  $maxRetries = 5;
  $retryDelay = 5;
  $result = '000';
  for ($i = 1; $i <= $maxRetries; ++$i) {
    $result = run('curl -sf -o /dev/null -w "%{http_code}" -H "Host: share.catrobat.org" https://localhost/api/health --max-time 10 -k || echo "000"');
    if ('200' === trim($result)) {
      info("Health check passed (attempt {$i})");

      return;
    }
    warning("Health check attempt {$i}/{$maxRetries} returned HTTP {$result}");
    if ($i === $maxRetries) {
      $body = run('curl -s -H "Host: share.catrobat.org" https://localhost/api/health --max-time 10 -k || echo "N/A"');
      warning("Final health check failed. Response body: {$body}");
    }
    if ($i < $maxRetries) {
      sleep($retryDelay);
    }
  }

  $message = "Health check failed after {$maxRetries} attempts (Final HTTP Code: {$result})";
  // The release is already live: put the release that was live before this deploy back.
  try {
    invoke('smoke_test:rollback');
  } catch (\Throwable $e) {
    warning("Rollback failed: {$e->getMessage()}");

    throw new \RuntimeException("{$message}; rollback failed ({$e->getMessage()}), the broken release is still live");
  }
  $message .= '; rolled back to release '.get('live_release_before_deploy');
  try {
    invoke('smoke_test:restart');
  } catch (\Throwable $e) {
    warning("Restart after the rollback failed: {$e->getMessage()}");
    $message .= "; restarting nginx, PHP-FPM and the workers failed ({$e->getMessage()}), restart them by hand";
  }

  throw new \RuntimeException($message);
});

// Not the next older release: that can be a deploy that failed half way. Read before deploy:symlink; empty on a first deploy.
task('deploy:remember_live', function () {
  set('live_release_before_deploy', basename(trim(run('readlink {{current_path}} || true'))));
});

// Migrations and the update:* tasks already ran and are not undone: migrations must stay compatible with the previous release.
task('smoke_test:rollback', function () {
  $live = get('live_release_before_deploy');
  if ('' === $live) {
    throw new \RuntimeException('no release was live before this deploy');
  }
  set('rollback_candidate', $live);
  invoke('rollback'); // also marks the failed release BAD_RELEASE, so a later rollback skips it
  // rollback aborts without an error when it is not confirmed (non-interactive): check where current points
  if (basename(trim(run('readlink {{current_path}}'))) !== $live) {
    throw new \RuntimeException("current does not point to release {$live}");
  }
});

task('smoke_test:restart', function () {
  run('sudo /usr/sbin/service nginx restart');
  run('sudo /usr/sbin/service php{{php_fpm_version}}-fpm restart');
  // The console of current (the release rolled back to), not of the failed release.
  run('cd {{current_path}} && {{bin/php}} bin/console messenger:stop-workers');
});

// ---------------------------------------------------
// Main deployment task
// ---------------------------------------------------

desc('Start the deployment process');
task('deploy', [
  'check:workers',
  'deploy:prepare',
  'deploy:clear_paths',
  'deploy:version',
  'deploy:vendors',
  'install:assets',
  'install:yarn',
  'deploy:encore',
  'deploy:player',
  'dump:env',
  'deploy:check-secrets',
  'deploy:jwt',
  'deploy:cache:clear',
  'database:migrate',
  'update:docs',
  'deploy:remember_live',
  'deploy:symlink',
  'restart:nginx',
  'restart:php-fpm',
  'restart:workers',
  'restart:nsfw-scanner',
  'update:flavors',
  'update:achievements',
  'update:tags',
  'update:extensions',
  'update:special',
  'smoke_test',
  'deploy:cleanup',
  'deploy:unlock',
  'slack:notify:success',
]);

// [Optional] if deploy fails automatically unlock.
after('deploy:failed', 'deploy:unlock');

// Migrate database before symlink new release.
// should maybe not be done automatically. we can do that no problem but that is not that nice.
// before('deploy:symlink', 'database:migrate');

before('deploy:prepare', 'slack:notify');
after('deploy:failed', 'slack:notify:failure');
