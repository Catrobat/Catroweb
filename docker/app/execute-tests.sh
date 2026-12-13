#!/usr/bin/env bash

php-fpm8.5 --daemonize
nginx

printf "\n START TESTS: \n"

printf "\n START PHPUNIT TESTS: \n"
bin/phpunit tests

printf "\n START BEHAT TESTS: \n"
bin/behat
