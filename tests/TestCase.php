<?php

namespace Goldnead\StatamicStorefront\Tests;

use Goldnead\StatamicStorefront\ServiceProvider;
use Statamic\Testing\AddonTestCase;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

abstract class TestCase extends AddonTestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected string $addonServiceProvider = ServiceProvider::class;

    protected function getPackageProviders($app)
    {
        return array_merge(parent::getPackageProviders($app), [
            \Goldnead\StatamicPayments\ServiceProvider::class,
            \Goldnead\StatamicProducts\ServiceProvider::class,
        ]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('statamic.system.multisite', false);
        $app['config']->set('auth.providers.users.driver', 'statamic');
    }
}
