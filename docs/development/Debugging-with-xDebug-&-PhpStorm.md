# Debugging with Xdebug & PhpStorm

The dev Docker image ships Xdebug 3 with `xdebug.mode=coverage` only. To step-debug, set `xdebug.mode=debug` and restart PHP: in Docker in `/etc/php/8.5/cli/php.ini` and `/etc/php/8.5/fpm/php.ini` (PHP-FPM behind nginx; restart the container), natively in the CLI and FPM `php.ini` (install with `pecl install xdebug` or the `php8.5-xdebug` package).

1. Set breakpoints in PhpStorm and click **Start Listening for PHP Debug Connections**.
2. Trigger a session:
   - Browser: the Xdebug helper extension.
   - CLI: `php -dxdebug.mode=debug -dxdebug.start_with_request=yes bin/behat -s <suite> <file>:<line>`
   - API clients: add `XDEBUG_SESSION=PHPSTORM` as a query parameter or cookie.

Behat runs noticeably slower with Xdebug enabled.
