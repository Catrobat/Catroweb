# How to Test

Setup: [Developer Quickstart](../setup/Developer-Quickstart.md). With Docker, prefix commands with `docker exec -it app.catroweb`. CI runs the same checks (`.github/workflows/`).

## PHPUnit

Config `phpunit.xml.dist`, tests in `tests/PhpUnit/`.

```bash
bin/phpunit tests
bin/phpunit tests --filter <method-name> <file-path>
bin/phpunit --coverage-html tests/TestReports/CoverageReports/PhpUnit \
  --coverage-clover=tests/TestReports/CoverageReports/PhpUnit/coverage.xml
```

## Behat

Config `behat.dist.php`, features in `tests/BehatFeatures/`, contexts in `src/System/Testing/Behat/Context/`. Always pass a suite (`-s`); without it hooks run for every suite.

```bash
bin/behat -s web-admin
bin/behat -s web-admin tests/BehatFeatures/web/admin/<file-name>.feature:<line-number>
bin/behat -s web-admin --rerun      # only previously failed scenarios
```

Failure artifacts: `tests/TestReports/TestScreenshots/`, `tests/TestReports/Behat/`. After JS changes in Docker, rebuild and copy `public/build/` into the container and clear the test cache (`bin/console cache:clear --env=test`).

## Static analysis

`yarn` is only installed on the host, not in `app.catroweb`. Running the full `yarn test` / `yarn fix` on the host also requires **PHP 8.5** and `composer install` (for `test-php` and `test-twig`).

If you use Docker without local PHP/Composer, run JS/CSS/Markdown/YAML checks on the host and PHP/Symfony checks inside `app.catroweb`:

```bash
# On the host (Node + Yarn):
yarn test-js && yarn test-css && yarn test-asset
# Or, with local PHP 8.5 + composer install:
yarn test     # Biome (JS/JSON/CSS), Prettier (MD/YAML), PHP-CS-Fixer, Twig CS Fixer
yarn fix

# Inside Docker (docker exec -it app.catroweb ...):
docker exec -it app.catroweb bin/php-cs-fixer fix --dry-run --allow-risky=yes --verbose --format=txt
docker exec -it app.catroweb bin/twig-cs-fixer lint
docker exec -it app.catroweb bin/phpstan analyse
docker exec -it app.catroweb bin/psalm
docker exec -it app.catroweb bin/console lint:twig templates/
docker exec -it app.catroweb bin/console lint:yaml translations/ config/ .github/ docker/
docker exec -it app.catroweb bin/console lint:container
```
