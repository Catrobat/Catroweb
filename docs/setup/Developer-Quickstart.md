# Developer Quickstart

Docker is the recommended setup and closest to CI. Native alternatives: [Ubuntu](Setup-guide-Ubuntu.md), [macOS](<./Setup-guide-macOS-(native,-no-Docker).md>).

The image builds the frontend with Node 26 and Yarn 4.12.0 (Corepack) in a build stage; the app container has only the `node` binary (code view export), no Yarn or `node_modules/`. Run `yarn` on the host.

## Docker setup

```bash
git clone <your-fork-url> && cd Catroweb
git remote add catroweb git@github.com:Catrobat/Catroweb.git
cd docker
docker compose -f docker-compose.dev.yaml up -d --build
docker exec -it app.catroweb php bin/console catrobat:reset --hard
```

- App: <http://localhost:8080/>, phpMyAdmin: <http://localhost:8081/>, Mailpit (all dev mail): <http://localhost:8025/>
- Background worker (`worker.catroweb`): processes queued emails (verification, password reset, parental consent), notifications, and async jobs so they arrive in Mailpit. Because `messenger:consume` is long-lived, restart it after PHP/template/translation changes (`docker compose -f docker-compose.dev.yaml restart worker.catroweb`).
- Translate buttons: add `--profile translation` to `up -d` to start LibreTranslate (first start downloads the language models). See [Machine Translation](../operations/Machine-Translation.md).
- `src/`, `assets/`, `templates/`, `config/` and `tests/` are mounted live. `vendor/` is built in the image; for IDE indexing copy it out with `sh docker/app/import-container-libraries.sh` (or run `composer install` locally).
- The app container runs nginx + PHP-FPM like production; the vhost is `docker/nginx/catroweb.conf`.
- After dependency or Dockerfile changes: `docker compose -f docker-compose.dev.yaml build --no-cache app.catroweb`, then `up -d`.
- Logs: `docker compose -f docker-compose.dev.yaml logs -f app.catroweb`.
- Host ports: app 8080 (all interfaces); on `localhost`: phpMyAdmin 8081, Elasticsearch 9200, Mailpit 8025 (catches all dev mail), LibreTranslate 5005 (only with `--profile translation`), docs-search embeddings 5006 (only with `--profile docs-search`). MariaDB (`db.catroweb.dev` / `catroweb_dev`, `root`/`root`) and headless Chrome publish on a **random** localhost port: find it with `docker compose -f docker-compose.dev.yaml port db.catroweb.dev 3306`.
- `up -d` waits until MariaDB, Chrome and Elasticsearch report healthy before it starts the app. Only the app (8080) listens on all interfaces; phpMyAdmin, Mailpit, Elasticsearch and the other tools listen on `localhost`.
- **ES major upgrades**: ES refuses a data volume from a non-adjacent major. Wipe: `docker compose -f docker-compose.dev.yaml rm -sf elasticsearch && docker volume rm docker_esdata1`, restart, `bin/console fos:elastica:populate`.
- **Second stack from a worktree**: `-p <project>` plus a `docker-compose.override.yaml` with `container_name` overrides (base compose hardcodes names) and `ports: !override`.
- CI-like test-only stack: `docker compose -f docker-compose.test.yaml up -d --build`.
- Apple Silicon: if the build fails the PHP version check, Sury's arm64 packages are behind amd64. Add `- PHP_MIN_VERSION=8.5.11` under `build.args` of `app.catroweb` in `docker-compose.dev.yaml` locally (don't commit it) until they catch up.

## Daily commands

```bash
git pull catroweb main
yarn test            # on host: all static checks (test-php and test-twig need local PHP 8.5 + composer install)
yarn fix             # on host: auto-fix
yarn test-js && yarn test-css && yarn test-asset   # on host without local PHP/Composer
docker exec -it app.catroweb bin/phpstan analyse
docker exec -it app.catroweb bin/psalm
docker exec -it app.catroweb bin/phpunit tests
docker exec -it app.catroweb bin/behat -s web-general     # always pass a suite
```

## Next

- [Workflow](../contributor-guide/Workflow.md)
- [Coding Standard](../contributor-guide/Coding-Standard.md)
- [How to Test](../contributor-guide/How-To-Test.md)
- [Architecture Overview](../architecture/Architecture-Overview.md)
