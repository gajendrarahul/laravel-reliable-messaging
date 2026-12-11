<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests;

use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Testbench;

abstract class TestCase extends Testbench
{
    /**
     * @param  Application  $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [ReliableMessagingServiceProvider::class];
    }

    protected function application(): Application
    {
        self::assertNotNull($this->app, 'The Testbench application is not booted.');

        return $this->app;
    }
}
