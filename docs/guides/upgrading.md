# Upgrading

There is no earlier release, so there is nothing to upgrade from yet. This page will list the steps for each release from 1.1.

The package follows [semantic versioning](../release/versioning-policy.md). After updating, publish any new migrations, run them, and then restart the workers:

```bash
composer update gajendrarahul/laravel-reliable-messaging
php artisan vendor:publish --tag=reliable-messaging-migrations
php artisan migrate
```

Compare your published `config/reliable-messaging.php` with the package's for new keys.

When rotating `APP_KEY`, keep the old key in `APP_PREVIOUS_KEYS` until every endpoint secret has been rotated, or workers cannot decrypt them.
