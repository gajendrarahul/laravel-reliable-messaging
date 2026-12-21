#!/usr/bin/env bash
# The baseline run: every scenario the harness has, on each engine in turn (they share a database name,
# so never at the same time). Usage: scripts/bench-all.sh <result directory> [engine...]
set -u
cd "$(dirname "$0")/.."
out="${1:?result directory}"; shift
engines=("${@:-pgsql18 mysql84}")
for engine in ${engines[@]}; do
    LRM_TEST_DATABASES="$engine" php benchmarks/bench.php b1 b3 b7 b11 b12 b6 \
        --server="$engine" --warmup=5 --window=15 --repeats=3 --terminal=1000000 --backlog=100000 --deliveries=200000 \
        --out="$out" 2>&1 | tee -a "$out/$engine-console.txt"
done
