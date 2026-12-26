# How to Deploy

The app is deployed with Deployer (`deploy.php`, one `share` stage). Production infrastructure (compose stacks, nginx vhosts, fail2ban, monitoring) is deployed separately from the private [`Catrobat/infrastructure`](https://github.com/Catrobat/infrastructure) repo on push to its `main`.

## Production (normal path)

1. Run the **Create Release PR** workflow. It bumps the version in `.env` and drafts a GitHub release.
2. Merge the release PR. The **Deployment** workflow (`.github/workflows/deployment.yaml`) runs on `.env` changes to `main` and deploys. It can also be started manually with a branch or tag.

### Scheduled release

Every 6 hours the **Scheduled Release** workflow (`.github/workflows/scheduled_release.yaml`) releases `main` on its own, without a release PR (`GITHUB_TOKEN` cannot get one past branch protection):

1. It stops when `main` has no commits since the latest release (version bumps don't count), while a release PR is open, or while a deploy runs or is queued.
2. The required checks run on pull requests only, so it starts them on `main`'s HEAD (`tests.yaml`, `code_quality.yaml`, `container_tests.yaml`, those that have not run there yet) and waits. Anything but all three green, or `main` moving on before they started, releases nothing; the next run tries again. Dispatched runs of these workflows have a concurrency group of their own, so neither pull request runs nor the daily `tests.yaml` run cancel them (and they cancel nothing).
3. It checks again that no release was published, no release PR opened and no deploy started meanwhile.
4. It tags that commit `vYY.M.patch` (the release PR's rule, counted from the latest release; a version some tag or release already holds, drafts included, moves on to the next patch), creates a prerelease with generated notes and starts the **Deployment** workflow with the tag. When the deploy succeeds, its `publish_release` job turns the prerelease into the latest release. If the newest prerelease already is that commit (its deploy failed), it deploys that tag again instead of creating another version. The release PR skips taken versions the same way.

A check that fails on a commit is not retried automatically: the next run sees the failed result on the same commit and releases nothing. Re-run the failed workflow on `main` by hand, or land a new commit.

`.env` keeps the `APP_VERSION` of the last release PR. A deploy of a tag `vX.Y.Z` passes `DEPLOY_VERSION`, and Deployer's `deploy:version` task writes it into the release's `.env` before `dump:env`, so cache busting (`?v=`) and Bugsnag's `appVersion` show the tag. The release PR counts its version from the latest release too, not from `.env`.

Run it by hand with `dry_run` (the default) to see what it would release; it starts and creates nothing then. A failed deploy leaves its release a prerelease: deploy it again with the tag (Deployment, `ref: vX.Y.Z`), which also makes it the latest release.

A release does not contain the test front controller `public/index_test.php`: Deployer's `deploy:clear_paths` task removes the files listed in `clear_paths` (`deploy.php`) before the release goes live.

A release built from an older ref (a branch or tag without that entry, or a rollback to a release deployed before it) still contains the file. Remove it on the server with `rm -f /var/www/share/releases/*/public/index_test.php`; neither the workflow nor `bin/dep rollback share` does.

Deployer's `smoke_test` task checks health on the server after the release is live; a failure rolls back to the release that was live before this deploy (remembered by `deploy:remember_live` before `deploy:symlink`, not the next older folder, which can be a deploy that failed half way), using Deployer's `rollback`, which marks the failed release `BAD_RELEASE`. It then restarts nginx, PHP-FPM and the workers (with the console of `current`, the release rolled back to) and still fails the deploy. The error message reports a failed rollback and a failed restart separately. If the rollback fails (for example, no release was live before this deploy), the broken release stays live: run `bin/dep rollback share` by hand. If only the restart fails, restart them by hand. Migrations, `update:docs` and the `update:*` tasks have already run and are not undone, so migrations must stay compatible with the previous release; after the rollback run `bin/console catrobat:docs:sync` ([User docs](User-Docs.md)). After a passing smoke test, `deploy:cleanup` keeps the newest 5 releases (`keep_releases`) and deletes older ones.

## User docs

The user docs (`user-docs/`) ship with every release and are synced into the database by the deploy (`catrobat:docs:sync`). A merged change to `user-docs/` goes live without a full deploy: the **User docs publish** workflow (`.github/workflows/docs-publish.yaml`, also startable by hand) runs Deployer's `docs:publish` task, which

1. does nothing (with a notice) while the live release has no `catrobat:docs:sync` command; any other console failure fails it,
2. stops right away when the live release's `user-docs/` already matches `main` (same content hash), for example because a deploy shipped it,
3. otherwise takes Deployer's deploy lock; while a deploy (also a manual one) holds it, it waits and retries with backoff for up to 30 minutes, then fails,
4. copies `user-docs/` of `main` into a versioned folder `current/user-docs.<hash>/` (rsync `--checksum`, unchanged files hard-linked from the live copy) and runs `bin/console catrobat:docs:sync` on that folder,
5. points `current/user-docs` at it: a symlink replaced atomically (`ln -sfn` to a temporary link, then `mv -T` over it). The first publish into a release moves the release's own folder to `user-docs.git`. It keeps the previous version (PHP-FPM's realpath cache can resolve the symlink to it for up to 120 s), deletes older ones and releases the lock.

On any failure before the swap, the new folder is deleted and the live docs stay as they were, so running the workflow again retries.

It uses the Deployment workflow's connection and secrets, but its own concurrency group (`docs-publish`): it never cancels a queued deploy. A newer publish replaces a queued older one (it checks out the newest `main`); a running one is not cancelled, since a cancelled run would leave the deploy lock behind (`bin/dep deploy:unlock share` removes it). The Deployment workflow in turn waits (up to 30 minutes) while a docs publish is running or queued. A later full deploy replaces the published copy with the same content from git.

Pull requests that change `user-docs/` run the `User docs [check]` job (locally `user-docs/check.sh`), which is part of `CI gate: static analysis`. Pull requests that change only `user-docs/` skip every other job (`.github/actions/code-changed`, self-test `test.sh`); skipped jobs count as passing for the required checks. Code-only pull requests skip the docs job.

## Manual deploy

Set in `.env.local` (credentials from the coordinator; VPN may be required):

```
DEPLOY_HOST=_HOST_
DEPLOY_USER=deploy        # default
DEPLOY_BRANCH=main        # default
SLACK_WEBHOOK=https://hooks.slack.com/services/_KEY_
```

Then `bin/dep deploy share`.

## Production maintenance commands

Run write commands from the application directory as `sudo -n -u www-data /usr/bin/php bin/console ...`, without `nice`, so generated files have the right owner and the invocation matches the sudo rule. See [Data consistency checks](Data-consistency.md).
