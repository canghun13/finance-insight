<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $config = $app['config'];
        if ($config->get('database.default') !== 'sqlite'
            || $config->get('database.connections.sqlite.database') !== ':memory:'
            || $config->get('database.connections.sqlite.url')
            || ! $config->get('database.connections.sqlite.foreign_key_constraints')
            || $config->get('session.driver') !== 'array'
            || $config->get('cache.default') !== 'array'
            || $config->get('queue.default') !== 'sync'
            || $config->get('mail.default') !== 'array') {
            throw new \RuntimeException('Tests require SQLite :memory:, foreign keys and isolated session, cache, queue and mail settings; check cached configuration.');
        }

        // Tests may exercise discovery and collection only through explicit HTTP fakes.
        \Illuminate\Support\Facades\Http::preventStrayRequests();

        return $app;
    }
}
