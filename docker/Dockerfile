# syntax=docker/dockerfile:1.7

# Dev/test image: nginx + PHP-FPM (Debian + Sury packages, as in production), the PHP dependencies including dev
# tools, and the frontend built by Vite. Node, Yarn and node_modules stay in the build stages: yarn runs on the host.

# PHP dependencies. Only the manifests, so a source change does not re-run composer install.
FROM composer:2.11.3 AS composer-build
WORKDIR /app
ENV COMPOSER_CACHE_DIR=/tmp/composer-cache
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    composer install --no-scripts --prefer-dist --no-progress --no-interaction

# Node: the runtime needs only the binary (the code view export runs export.mjs with it, see CodeExportRunner).
# Same Debian release as the runtime, so the binary finds its libraries there. Moving LTS tags can drop bundled tools
# such as Corepack.
FROM node:26-bookworm-slim AS node

# Frontend build (runs in parallel with the runtime's apt-get)
FROM node AS node-build
WORKDIR /app
# Node 25+ no longer bundles Corepack, so it is installed explicitly.
RUN npm install -g corepack@0.36.0 && corepack enable && corepack prepare yarn@4.12.0 --activate
COPY package.json yarn.lock .yarnrc.yml ./
RUN --mount=type=cache,target=/root/.yarn/berry/cache \
    yarn install --immutable
COPY vite.config.mjs postcss.config.js biome.json .prettierrc.json ./
COPY vite/ vite/
COPY .env .env.dev .env.test .env.prod ./
COPY assets/ assets/
COPY templates/ templates/
RUN yarn run dev

FROM debian:bookworm-slim
ARG DEBIAN_FRONTEND=noninteractive

# Xdebug (coverage mode) for PHPUnit coverage and Behat --xdebug; false leaves it out.
ARG INSTALL_XDEBUG=true

# Minimum PHP patch release (security floor). Bumping it also busts the cached apt layer below.
# A build arg, so a platform whose packages lag behind (Sury's arm64) can build with a lower floor locally.
ARG PHP_MIN_VERSION=8.5.12

# PHP from Sury, as in production. The Sury key is trusted for the Sury repository only (signed-by).
# librsvg2-bin, sox, libsox-fmt-mp3, pngquant: Scratch asset conversion (AssetNormalizer); acl: set-var-permissions.sh;
# libatomic1: the node binary copied below.
RUN apt-get update && \
    apt-get install -yq --no-install-recommends ca-certificates curl && \
    curl -fsSL -o /usr/share/keyrings/sury-php.gpg https://packages.sury.org/php/apt.gpg && \
    echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ bookworm main" > /etc/apt/sources.list.d/php.list && \
    apt-get update && \
    apt-get install -yq --no-install-recommends \
    php8.5-cli \
    php8.5-common \
    php8.5-curl \
    php8.5-dom \
    php8.5-gd \
    php8.5-imagick \
    php8.5-intl \
    php8.5-mbstring \
    php8.5-mysql \
    php8.5-xml \
    php8.5-zip \
    php8.5-bcmath \
    php8.5-fpm \
    $([ "$INSTALL_XDEBUG" = "true" ] && echo php8.5-xdebug) \
    librsvg2-bin \
    sox \
    libsox-fmt-mp3 \
    pngquant \
    acl \
    libatomic1 \
    nginx && \
    php -r 'exit(version_compare(PHP_VERSION, getenv("PHP_MIN_VERSION"), ">=") ? 0 : 1);' && \
    rm -rf /var/lib/apt/lists/*

# Web server: nginx + PHP-FPM, as in production. FPM keeps the container environment (e.g. LIBRETRANSLATE_URL).
# PHP upload limits fit the admin upload page (up to 100 MB). Xdebug: coverage only (see Debugging-with-xDebug docs).
COPY docker/nginx/catroweb.conf /etc/nginx/sites-available/catroweb.conf
RUN rm /etc/nginx/sites-enabled/default && \
    ln -s /etc/nginx/sites-available/catroweb.conf /etc/nginx/sites-enabled/catroweb.conf && \
    mkdir -p /run/php && \
    printf "\n%s\n" "clear_env = no" >> /etc/php/8.5/fpm/pool.d/www.conf && \
    for sapi in fpm cli; do \
      printf "\n%s\n%s\n" "upload_max_filesize = 100M" "post_max_size = 105M" >> /etc/php/8.5/$sapi/php.ini; \
      if [ "$INSTALL_XDEBUG" = "true" ]; then printf "\n%s\n" xdebug.mode=coverage >> /etc/php/8.5/$sapi/php.ini; fi; \
    done

COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=composer-build /usr/bin/composer /usr/bin/composer
RUN node --version

WORKDIR /var/www/catroweb

COPY --from=composer-build /app/vendor vendor

# Generate jwt config in container (will be overwritten with host keys if they exist)
COPY docker/app/init-jwt-config.sh docker/app/init-jwt-config.sh
RUN sh docker/app/init-jwt-config.sh

# Sources, roughly from least to most often changed: a change invalidates every layer after it.
COPY .env .env.dev .env.test .env.prod ./
COPY composer.json composer.lock symfony.lock ./
COPY behat.dist.php phpunit.xml.dist ./
COPY config/ config/
COPY translations/ translations/
COPY docker/ docker/
COPY migrations/ migrations/
COPY bin/ bin/
COPY --from=composer-build /app/bin bin
# The web server (www-data) writes uploads and test files here. Owning them is cheaper than a chmod -R layer, which
# would copy every file again.
COPY public/ public/
COPY --chown=www-data:www-data public/resources/ public/resources/
COPY --chown=www-data:www-data public/resources_test/ public/resources_test/
COPY assets/ assets/
COPY templates/ templates/
COPY src/ src/
COPY --chown=www-data:www-data tests/ tests/

# Vite emits bundled JS/CSS/fonts/manifest under public/build/, and the staticCopy plugin lands Twig-referenced images
# at public/images/ + the favicon at the public/ root so asset('images/...') and /favicon.ico resolve.
COPY --from=node-build /app/public/build/ public/build/
COPY --from=node-build /app/public/images/ public/images/
COPY --from=node-build /app/public/favicon.ico public/favicon.ico

# Behat config (behat.dist.php) reads these:
ENV BEHAT_BASE_URL=http://app.catroweb/index_test.php/ \
    BEHAT_CHROME_API_URL=http://chrome.catroweb:9222

# Overwrite project config (the compose files pass dev or test; the SBOM scan builds without build args):
ARG APP_ENVIRONMENT=test
RUN echo APP_ENV=$APP_ENVIRONMENT > .env.local && \
    printf "%s\n" DATABASE_URL=pdo-mysql://root:root@db.catroweb.dev:3306/catroweb_dev \
     ELASTICSEARCH_URL=http://elasticsearch:9200/ \
     ES_HOST=elasticsearch \
     ES_PORT=9200 > .env.dev.local && \
    printf "%s\n" DATABASE_URL=pdo-mysql://root:root@db.catroweb.test:3306/catroweb_test \
     ELASTICSEARCH_URL=http://elasticsearch:9200/ \
     ES_HOST=elasticsearch \
     ES_PORT=9200 > .env.test.local

# Checks that the kernel boots and installs bundle assets.
RUN sh docker/app/prepare-test-env.sh

EXPOSE 80
CMD ["sh", "-c", "php-fpm8.5 --daemonize && exec nginx -g 'daemon off;'"]
