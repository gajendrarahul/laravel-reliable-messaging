#!/usr/bin/env bash
# Installs the package into a new Laravel application, in a throwaway container, and sends one webhook
# from its outbox to its own inbox over HTTP, on PostgreSQL and MySQL. The classes are the ones in the
# user guides.
#
#   scripts/fresh-install.sh <image> <laravel major> [database...]
#   scripts/fresh-install.sh lrm-php:8.3-full 12
#   scripts/fresh-install.sh lrm-php:8.4-full 13 pgsql18
#
# REQUIRE_FLAGS is added to "composer require" (for example -W).
# Needs the test databases of docker-compose.test.yml and a network (it downloads Laravel).
# IT DROPS EVERY TABLE of the lrm_test database, so do not run it beside the test suite.
set -euo pipefail
cd "$(dirname "$0")/.."
image="${1:?image}"; laravel="${2:?laravel major}"; shift 2
databases=("${@:-pgsql18 mysql84}")
docker run --rm --network host -u "$(id -u):$(id -g)" -e HOME=/tmp -e COMPOSER_HOME=/tmp/composer -e REQUIRE_FLAGS="${REQUIRE_FLAGS:-}" \
    -v "$(command -v composer)":/usr/local/bin/composer:ro -v "$PWD":/src:ro -w /tmp "$image" \
    bash /src/scripts/fresh-install/run.sh "$laravel" ${databases[*]}
