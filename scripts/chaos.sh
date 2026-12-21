#!/usr/bin/env bash
# The chaos run of success criterion S2: workers are killed with SIGKILL while messages are being
# delivered, on each engine in turn, for 15 minutes by default, and the invariants are checked at the end
# (tests/Failure/ChaosTest.php says which). It needs the test databases up (docker compose up -d).
#
#   scripts/chaos.sh [seconds] [engine...]      e.g.  scripts/chaos.sh 900 pgsql18 mysql84
#
# LRM_TEST_SEED=<n> repeats a run that failed; the seed is printed in the failure message.
set -eu
cd "$(dirname "$0")/.."
seconds="${1:-900}"; shift || true
engines="${*:-pgsql18 mysql84}"
for engine in $engines; do
    echo "== chaos on ${engine} for ${seconds} s"
    LRM_TEST_CHAOS_SECONDS="$seconds" LRM_TEST_CHAOS_DELIVERIES="${LRM_TEST_CHAOS_DELIVERIES:-5000}" \
        LRM_TEST_DATABASES="$engine" vendor/bin/phpunit --no-progress tests/Failure/ChaosTest.php
done
