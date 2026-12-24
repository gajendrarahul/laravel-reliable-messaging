#!/usr/bin/env bash
# S16: the resident memory of one worker over 1,000,000 deliveries (benchmark B6), on one engine.
#
#   scripts/memory-soak.sh mysql84 benchmarks/results/<date>-s16-<env>
#   DELIVERIES=20000 scripts/memory-soak.sh pgsql18 /tmp/soak        (a short try)
#
# It takes hours, and the machine must stay awake: time asleep counts towards MAX_SECONDS (8 hours).
# The database is a throwaway container that keeps its data on disk, because docker-compose.test.yml
# keeps it in memory. It uses the port of the test database, so stop that one first.
set -euo pipefail
cd "$(dirname "$0")/.."
server="${1:?pgsql18 or mysql84}"; out="${2:?output directory}"
name="lrm-s16-$server"
image() { grep -o "image: $1@sha256:[0-9a-f]*" docker-compose.test.yml | head -1 | cut -d' ' -f2; }

case "$server" in
    pgsql18)
        run=(-p 127.0.0.1:54318:5432 -e POSTGRES_USER=lrm -e POSTGRES_PASSWORD=lrm -e POSTGRES_DB=lrm_test
            -v "$PWD/docker/postgres/init.sql:/docker-entrypoint-initdb.d/init.sql:ro" "$(image postgres:18)")
        ready="psql -h 127.0.0.1 -U lrm -d lrm_tenant_b -c 'select 1'" ;;
    mysql84)
        run=(-p 127.0.0.1:33084:3306 -e MYSQL_ROOT_PASSWORD=root -e MYSQL_USER=lrm -e MYSQL_PASSWORD=lrm -e MYSQL_DATABASE=lrm_test
            -v "$PWD/docker/mysql/init.sql:/docker-entrypoint-initdb.d/init.sql:ro" "$(image mysql:8.4)"
            --binlog-format=ROW --transaction-isolation=REPEATABLE-READ)
        ready="mysql -h 127.0.0.1 -ulrm -plrm -e 'select 1' lrm_tenant_b" ;;
    *) echo "unknown server $server"; exit 2 ;;
esac

mkdir -p "$out"
trap 'docker rm -f -v "$name" >/dev/null 2>&1 || true' EXIT
docker run -d --name "$name" "${run[@]}" >/dev/null

for _ in $(seq 1 90); do
    if docker exec "$name" sh -c "$ready" >/dev/null 2>&1; then up=yes; break; fi
    sleep 2
done
[ "${up:-}" = yes ] || { echo "$server did not start"; docker logs --tail 20 "$name"; exit 1; }

LRM_BENCH_MEMORY_MAX_SECONDS="${MAX_SECONDS:-28800}" php benchmarks/bench.php b6 --server="$server" \
    --deliveries="${DELIVERIES:-1000000}" --out="$out" </dev/null 2>&1 | tee "$out/$server-b6-console.txt"
