#!/usr/bin/env bash
# Runs the whole suite on another PHP version, in a throwaway copy of the repository (the working tree
# and its vendor directory are not touched), against the test databases that are already up.
#
#   scripts/matrix.sh <image> <label> [composer update flags...]
#   MATRIX_PHPUNIT_ARGS='tests/Concurrency' scripts/matrix.sh lrm-php:8.3-full php83 (only some tests)
#   scripts/matrix.sh lrm-php:8.3-full php83-laravel12-lowest --prefer-lowest --prefer-stable -W
#   MATRIX_REQUIRE='orchestra/testbench:^10.0' scripts/matrix.sh lrm-php:8.4-full php84-laravel12 -W   (Laravel 12, stable dependencies)
#
# The images are built from docker/php/Dockerfile (pdo_pgsql, pdo_mysql, pcntl, sockets, redis). The databases are reached on 127.0.0.1
# through the host network. Output goes to stdout (redirect it: it is the whole PHPUnit log, and the summary is at the end), and the exit status is PHPUnit's.
set -euo pipefail
cd "$(dirname "$0")/.."
image="${1:?image}"; label="${2:?label}"; shift 2
flags=("${@:---prefer-stable}")
docker run --rm --network host -u "$(id -u):$(id -g)" -e HOME=/tmp -e COMPOSER_HOME=/tmp/composer \
    -e LRM_TEST_DATABASES="${LRM_TEST_DATABASES:-pgsql18,mysql84}" -e LRM_TEST_REDIS_PORT="${LRM_TEST_REDIS_PORT:-63790}" \
    -v "$(command -v composer)":/usr/local/bin/composer:ro -v "$PWD":/src:ro -w /tmp "$image" sh -c '
        set -e
        mkdir /tmp/w && cd /src && tar cf - --exclude=./vendor --exclude=./.git --exclude=./build --exclude=./.phpunit.cache --exclude=./.deptrac.cache --exclude=./benchmarks/results . | (cd /tmp/w && tar xf -)
        cd /tmp/w
        if [ -n "'"${MATRIX_REQUIRE:-}"'" ]; then php -d memory_limit=-1 /usr/local/bin/composer require --dev --no-update --no-interaction '"${MATRIX_REQUIRE:-}"' >/tmp/composer-require.log 2>&1 || { cat /tmp/composer-require.log; exit 1; }; fi
        php -d memory_limit=-1 /usr/local/bin/composer update '"${flags[*]}"' --no-progress --no-interaction >/tmp/composer.log 2>&1 || { tail -20 /tmp/composer.log; exit 1; }
        echo "php $(php -r "echo PHP_VERSION;") laravel $(php -d memory_limit=-1 /usr/local/bin/composer show laravel/framework 2>/dev/null | grep -m1 versions | tr -s " ")"
        rc=0
        php -d memory_limit=-1 vendor/bin/phpunit --no-progress '"${MATRIX_PHPUNIT_ARGS:-}"' >/tmp/phpunit.log 2>&1 || rc=$?
        cat /tmp/phpunit.log
        # CI also analyses the lowest dependency set.
        case "'"${flags[*]}"'" in
            *--prefer-lowest*) php -d memory_limit=-1 vendor/bin/phpstan analyse --memory-limit=1G --no-progress || rc=$? ;;
        esac
        exit $rc
    ' | sed "s/^/[$label] /"
