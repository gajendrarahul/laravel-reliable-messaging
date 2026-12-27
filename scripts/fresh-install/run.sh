#!/usr/bin/env bash
# The part of scripts/fresh-install.sh that runs inside the container.
set -euo pipefail
laravel="$1"; shift

mkdir /tmp/pkg && (cd /src && tar cf - --exclude=./vendor --exclude=./.git --exclude=./build --exclude=./benchmarks/results .) | (cd /tmp/pkg && tar xf -)

composer create-project --no-progress --no-interaction "laravel/laravel:^${laravel}.0" /tmp/app >/tmp/create.log 2>&1 || { tail -20 /tmp/create.log; exit 1; }
cd /tmp/app
composer config repositories.lrm path /tmp/pkg
composer require --no-progress --no-interaction ${REQUIRE_FLAGS:-} 'gajendrarahul/laravel-reliable-messaging:@dev' >/tmp/require.log 2>&1 || { tail -20 /tmp/require.log; exit 1; }
composer show laravel/framework | grep -m1 versions
composer show guzzlehttp/guzzle | grep -m1 versions

php artisan vendor:publish --tag=reliable-messaging-config
php artisan vendor:publish --tag=reliable-messaging-migrations
php /src/scripts/fresh-install/prepare.php /tmp/app code
composer dump-autoload --quiet
cp config/reliable-messaging.php /tmp/before-inbox.php

export LOG_CHANNEL=single QUEUE_CONNECTION=sync CACHE_STORE=array SESSION_DRIVER=array
export DB_HOST=127.0.0.1 DB_DATABASE=lrm_test DB_USERNAME=lrm DB_PASSWORD=lrm

for database in "$@"; do
    case "$database" in
        pgsql15) export DB_CONNECTION=pgsql DB_PORT=25415 ;;
        pgsql16) export DB_CONNECTION=pgsql DB_PORT=25416 ;;
        pgsql17) export DB_CONNECTION=pgsql DB_PORT=25417 ;;
        pgsql18) export DB_CONNECTION=pgsql DB_PORT=25418 ;;
        mysql84) export DB_CONNECTION=mysql DB_PORT=23084 ;;
        mysql9) export DB_CONNECTION=mysql DB_PORT=23090 ;;
        *) echo "unknown database $database"; exit 2 ;;
    esac

    echo "== $database"
    # Steps 6 to 8 of the guide, in its order: the endpoint first, then its secret, then the source.
    cp /tmp/before-inbox.php config/reliable-messaging.php
    unset SHOP_WEBHOOK_SECRET
    : >storage/logs/laravel.log
    php artisan migrate:fresh --force
    php artisan outbox:status
    export "$(php artisan demo:endpoint http://127.0.0.1:8000/webhooks/shop | grep '^SHOP_WEBHOOK_SECRET=')"
    php /src/scripts/fresh-install/prepare.php /tmp/app inbox

    php artisan serve --host=127.0.0.1 --port=8000 --no-reload >/tmp/serve.log 2>&1 &
    server=$!
    for _ in $(seq 50); do curl -s -o /dev/null http://127.0.0.1:8000/ && break; sleep 0.2; done

    # The outputs the guide promises.
    expect() { local wanted="$1"; shift; "$@" | tee /tmp/out.log; grep -qF "$wanted" /tmp/out.log || { echo "expected: $wanted"; cat /tmp/serve.log storage/logs/laravel.log; kill "$server"; exit 1; }; }
    expect 'Recorded order 42' php artisan demo:order 42
    expect 'Stopped (empty) after 1 deliveries: 1 delivered.' php artisan outbox:work --stop-when-empty
    expect 'Stopped (empty) after 1 messages: 1 processed.' php artisan inbox:work --stop-when-empty
    grep -F 'Order received' storage/logs/laravel.log || { echo 'no "Order received" log line'; kill "$server"; exit 1; }

    php artisan messaging:health || test $? -eq 1

    kill "$server"; wait "$server" 2>/dev/null || true
done

echo "fresh install passed: Laravel ${laravel}, $*"
