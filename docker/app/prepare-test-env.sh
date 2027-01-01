#!/usr/bin/env bash

# Build step of docker/Dockerfile. Fails the build when the kernel does not boot.
bin/console assets:install --symlink public || exit 1
bin/console cache:warmup -e test || exit 1

# var/ is bind-mounted by both compose files, so the warmed cache would only make the image bigger.
rm -rf var/cache/* var/log/*
sh docker/app/set-var-permissions.sh

# The Dockerfile copies their content owned by www-data; the directories themselves were created by an earlier COPY.
chown www-data:www-data public/resources public/resources_test

echo "Test environment prepared"
