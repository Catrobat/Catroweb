# Catroweb - Project Guide for Claude

Catroweb is the share/communication platform for the Catrobat community: Symfony PHP app with a Vite frontend.

Add real gotchas here when you hit them (not per-feature change notes; nothing the code already says). When code, tooling or setup commands change, update `docs/`, `README.md` and `.github/*.md` in the same PR. Run `yarn run fix-asset` after editing markdown.

## Tech Stack

- **Backend**: PHP 8.5, Symfony 8
- **Frontend**: JavaScript (ES6+), plain CSS, Vite 8 (via `pentatrion/vite-bundle`), Stimulus
- **Database**: MariaDB 10.11; **Search**: Elasticsearch 9
- **CSS**: Bootstrap 5, Material Design Components
- **Package Managers**: Composer, Yarn 4 via Corepack (`corepack enable`, `nodeLinker: node-modules`)

## Command Execution

- **yarn commands**: run locally.
- **PHP commands**: native first (`bin/console`, `bin/phpunit`, `bin/phpstan`, `bin/psalm`, `bin/php-cs-fixer`). Fall back to `docker exec app.catroweb ...` only when Docker is confirmed running — the maintainer does not always run Docker.
- CI: `yarn install --immutable`; avoid `actions/setup-node` with `cache: yarn` (calls system Yarn before Corepack).

## Key Commands

```bash
composer install && yarn install
yarn run dev          # Dev build (one-shot)
yarn run build        # Prod build (PurgeCSS + Bugsnag sourcemap upload)
yarn run watch        # vite build --watch
yarn run dev-server   # Vite dev server with HMR on :5173

yarn test / yarn run fix                 # all linters / all fixers
yarn run test-js   / fix-js              # Biome (JS/JSON)
yarn run test-css  / fix-css             # Biome (CSS)
yarn run test-asset / fix-asset          # Prettier (MD/YAML)
yarn run test-php  / fix-php             # PHP CS Fixer
yarn run test-twig / fix-twig            # Twig CS Fixer

yarn run reset        # bin/console catro:reset --hard --limit 20
```

## Docker

```bash
docker compose -f docker/docker-compose.dev.yaml up -d
docker compose -f docker/docker-compose.dev.yaml build --no-cache app.catroweb   # after dependency changes
```

MariaDB (`db.catroweb.dev` / `catroweb_dev`, `root`/`root`) and headless Chrome publish on a **random** localhost port: `docker compose -f docker/docker-compose.dev.yaml port db.catroweb.dev 3306`. Other ports and profiles: [Developer Quickstart](../docs/setup/Developer-Quickstart.md#docker-setup).

- Volume-mounted: `assets/`, `src/`, `templates/`, `config/`, `tests/`. **Not** mounted: `node_modules/`, `vendor/`, `public/build/`, `behat.dist.php`.
- After JS changes for Behat: `yarn run dev && docker cp public/build/. app.catroweb:/var/www/catroweb/public/build/ && docker exec app.catroweb bin/console cache:clear --env=test`.
- When `yarn run dev-server` runs, `pentatrion/vite-bundle` auto-detects it and serves via HMR; otherwise it reads `public/build/.vite/manifest.json`.
- ES major upgrade or a second stack from a worktree: see [Developer Quickstart](../docs/setup/Developer-Quickstart.md#docker-setup).

## Frontend

- New page-level UI behavior goes into Stimulus controllers. Migrate existing vanilla files incrementally when touching them; no new `DOMContentLoaded` bootstrapping where a controller can own the lifecycle.
- Stimulus controllers are not registered globally: the entry of the page that renders the markup calls `app.register('<identifier>', Controller)` (`app` from `assets/bootstrap.js`), or the markup stays inert without an error. A page that needs a component (e.g. `md-filled-text-field`) imports it in its own entry; nothing global defines it.
- Event delegation: use `.closest()`, not `.matches()`.
- Material text fields don't submit on Enter by themselves (their `<input>` is in the shadow root). `assets/Components/TextField.js` clicks the `button[type="submit"]` of the surrounding `form` or `[role="form"]`: give a new form one, or Enter does nothing.
- Horizontal scroll math goes through `assets/Components/HorizontalScroll.js`: in right-to-left pages `scrollLeft` is 0 at the start and negative towards the end, so never compare it with `scrollWidth` directly.
- Nothing may download alongside the render-blocking CSS: `modulepreload` is off (`config/packages/pentatrion_vite.php`) and Early Hints carry only stylesheets. Why: the comment in that file. Render the LCP text in Twig, not from an API fetch.
- A new or removed translation key goes into **every** `translations/catroweb.*.yaml` in the same PR (AI translation is fine, say so in the PR); `TranslationFilesTest` fails otherwise. See `docs/contributor-guide/Translations.md`.
- Twig → JS data: `data-trans-*` for translations, `data-base-url` for the API prefix; escape with `escapeHtml()`/`escapeAttr()`.
- Write API calls must parse a 403 body: `"Email verification required."` vs `"Your account has been suspended."` vs generic.
- Guest → login → action: store the pending action in `sessionStorage`, validate context (same project ID), remove it immediately after reading.
- Web → API auth: JS sends `Authorization: 'Bearer ' + getCookie('BEARER')`; the `api` firewall is stateless.

### CSS

- Plain CSS only (no Sass). Bootstrap is imported precompiled in `assets/Layout/Base.css`; shared custom properties live in `assets/Layout/Variables.css`.
- Dark mode: use `light-dark(light, dark)`, not `@media (prefers-color-scheme)` (Bootstrap's `data-bs-theme` overrides the media query).
- **Keep the `:root:not([data-bs-theme='dark']) { color-scheme: light; }` rule in `BootstrapOverwrite.css`, `:not()` included**: without it every `light-dark()` value breaks in light mode, without the `:not()` it is pinned to light in dark mode. Why: the comment above the rule.
- PurgeCSS runs only in the prod build and keeps a class only if it appears in `templates/`, `assets/**/*.js` or `assets/**/*.svg`. Classes added any other way need the `PURGE_SAFELIST` in `vite/plugins.mjs`.
- The advisory **Visual snapshots** CI job catches CSS only the prod build breaks; accept intended changes with `tests/visual/accept.sh <pr>` ([Visual-Regression.md](../docs/contributor-guide/Visual-Regression.md)).
- `--primary` adapts to dark mode (text/borders/links); `--primary-bg` is always dark for filled surfaces with `--on-primary` (#fff) text. MDC uses `--mdc-theme-primary: var(--primary-bg, var(--primary))`.
- WCAG AA: Bootstrap `text-muted` (#6c757d on white, 4.48:1) fails. Use `light-dark(#5a6374, #a0aec0)`. Bootstrap `*-subtle` badges can fail in dark mode; override with explicit `light-dark()` colors.
- No empty rule blocks.
- Right-to-left locales (`textDirection()` Twig function sets `<html dir>`) load Bootstrap's mirrored build (`bootstrap_rtl` entry instead of `bootstrap_ltr`, both before `base_layout`). In our own CSS use logical properties (`inset-inline-start`, `margin-inline-start`, `text-align: start`), not `left`/`right`; box shadows have none, override them under `[dir='rtl']`.
- Themes are the CSS entries in `vite/entries.mjs`. **Keep the identical pocketcode copies** (phirocode, pocketalice, mindstorms, pocketgalaxy): Rollup dedupes them, and `cssEntryWrappers` in `vite/plugins.mjs` keeps one manifest entry per theme.

## PHP

Before committing (all must pass): `bin/php-cs-fixer fix <file>` → `bin/phpstan analyse <file>` → `bin/psalm <file>` → `bin/phpunit --filter ClassName`.

- PHP-CS-Fixer: one file per invocation; use `--using-cache=no` on generated OpenAPI files (CI runs without cache).
- PHPUnit 13: `createStub()` for return values, `createMock()` only with `expects()`. Never stub `Request` or `RateLimiterFactory`; see [CLAUDE_PHPUNIT_MOCKING.md](CLAUDE_PHPUNIT_MOCKING.md).
- Doctrine DQL uses property names (`c.isReported`), not column names. `INSTANCE OF` takes no parameters: `'n INSTANCE OF '.Foo::class`.
- Avoid raw SQL in repositories: Behat creates tables via the Doctrine schema tool, names can differ.
- `TranslatorAwareTrait`: `$translator` is private; use `$this->trans('key')` (no domain arg). **Without a locale it translates to English**, not the request's language: pass `Accept-Language`, or override `trans()` as `NotificationsResponseManager` does.
- Never set `Location` on a 2xx non-201 response: FastCGI rewrites `200 + Location` into `302` (the dev cli-server doesn't, so only prod breaks). Use `Content-Location`.
- `kernel.terminate` fires in-process in tests; its exceptions propagate.
- DI: autowiring silently skips variadic constructor parameters (inject a tagged iterator), and a `config/packages/*` definition of an `App\` class is overwritten by the `App\` resource load in `services.php` (use `#[Autowire]` on the class).
- **Messenger handlers never call `EntityManager::clear()`**: tests run queues `sync://`, inside the dispatching request, so it detaches the request's entities; detach what the handler created instead. Services holding per-job state implement `ResetInterface` (a worker handles many jobs).
- Entity ids are random UUIDv4 (`MyUuidGenerator`): never order or page by `id` alone; it is only a tie-breaker.
- Time zones: PHP runs in UTC, prod MariaDB in CET. New timestamp columns use the `utc_datetime` type; migrations use `UTC_TIMESTAMP()`, never `CURRENT_TIMESTAMP`.
- Migrations run before the new release goes live, and a rollback doesn't run `down()`: a new `NOT NULL` column needs a server-side default so the old code can still insert.
- New service or listener not picked up in PHPUnit? `bin/console cache:clear --env=test` (the test kernel keeps its cached container).
- Fixing a baselined Psalm issue fails CI with `UnusedBaselineEntry`: delete the entry from `psalm-baseline.xml`.

## API

- OpenAPI spec in `src/Api/OpenAPI/`. After `yarn run generate-api`: `bin/rector process src/Api/OpenAPI/Server/ && bin/php-cs-fixer fix src/Api/OpenAPI/Server/ --using-cache=no`, then fix calling code.
- **Never `$ref` enums in response models** — JMS Serializer emits objects. Inline `type: string` + `enum: [...]`.
- Feature services live in `src/Api/Services/{Feature}/` (Facade, Loader, Processor, RequestValidator, ResponseManager).
- **Register every API handler** in `config/services.php`: `$services->set(XxxApi::class)->tag('open_api_server.api', ['api' => 'xxx'])`. Tag = lowercase OpenAPI tag; missing → 500.
- Validation: 400 for query parameters, 422 for request bodies.
- **Cursors encode the sort key and the id** (`KeysetCursorTrait`), never a bare id; rate limiters, write blocks for unverified/suspended users and the `?limit=` cap: read [API implementation notes](../docs/development/API-Implementation.md) before adding an endpoint.
- `config/packages/security.php`: admin rules and explicit `PUBLIC_ACCESS` GET rules must come BEFORE the `^/api` catch-all.

## Admin roles (Sonata)

- Section access comes from `ROLE_<ADMIN_SERVICE_ID>_ALL` (dots → `_`); a role naming a missing admin grants nothing, silently. Scoped roles get these plus `ROLE_SONATA_ADMIN`, never `ROLE_ADMIN`.
- `ROLE_SONATA_ADMIN` only passes `^/admin/`: every custom admin controller action must call `$this->admin->checkAccess()` itself.
- No select box over users, projects or studios (an `EntityType`, or a filter on the association itself): it loads the whole table on every visit. Filter by `user.username`; in forms use `ModelAutocompleteType`, which checks `list` on the searched admin. Scoped roles lack that, so pass `'target_admin_access_action' => UserAdmin::AUTOCOMPLETE` (`AutocompleteAccessTrait`) and grant the role `ROLE_<SEARCHED_ADMIN_ID>_AUTOCOMPLETE`.

## Moderation

`src/Moderation/`: read [Content moderation → Code rules](../docs/operations/Content-Moderation.md#code-rules) before changing it (`ContentVisibilityManager` does not flush; callers own the transaction).

## Behat

**Always pass `-s <suite>`** — without it, hooks run 20+ times per test. Suites are defined in `behat.dist.php`; a new suite also needs the matrix in `.github/workflows/tests.yaml`, and in Docker a `docker cp behat.dist.php app.catroweb:/var/www/catroweb/behat.dist.php`.

```bash
docker exec app.catroweb bin/behat -f pretty -s web-admin "tests/BehatFeatures/web/admin/file.feature:206"
```

- Assertion steps, fixtures, redirects, `index_test.php`, flakiness: read [Behat Test Guidelines → Gotchas](../docs/contributor-guide/Behat-Test-Guidelines.md#gotchas) before writing a scenario.

## Git

- `user-docs/` (user guides, CC BY-SA 4.0) is Prettier-ignored and checked by `user-docs/check.sh`. A PR touching only `user-docs/` skips every other workflow's jobs (`.github/actions/code-changed`); a new heavy workflow or required job needs the same `changes` gate.
- New issue in a worktree: `git worktree add .claude/worktrees/<name> -b feature/<issue>-<desc> origin/main`.

## Deploy Gotcha

**Keep the `messenger:stop-workers` signal pool in the database** (`config/packages/cache.php`): it is how a deploy restarts the systemd `catroweb-worker@<queue>` workers, which never read a new release's `var/cache`. See `docs/operations/Background-Jobs.md`.

**Don't set `TRUSTED_PROXIES=REMOTE_ADDR`**: nginx (infrastructure repo, Cloudflare ranges only) already resolves the visitor from `CF-Connecting-IP`, so `getClientIp()` is the visitor; the origin is reachable directly, so trusting proxies lets clients spoof `X-Forwarded-For`.

Protected project files (`/project-files/{id}/assets/{path}`): the nginx `^~ /project-files/` routing prefix must be live before deploying. See `docs/operations/Protected-Project-Files.md`.

## More

- [docs/README.md](../docs/README.md): index of setup, contributor, architecture (ADRs) and operations docs.
- [CLAUDE_PHPUNIT_MOCKING.md](CLAUDE_PHPUNIT_MOCKING.md): PHPUnit 13 stub vs mock rules.
