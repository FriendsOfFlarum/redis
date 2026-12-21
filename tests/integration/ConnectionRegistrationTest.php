<?php

/*
 * This file is part of fof/redis.
 *
 * Copyright (c) Bokt.
 * Copyright (c) Blomstra Ltd.
 * Copyright (c) FriendsOfFlarum
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Redis\Tests\integration;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Redis\Factory;
use PHPUnit\Framework\Attributes\Test;

class ConnectionRegistrationTest extends TestCase
{
    use RedisTestConfig;

    protected function tearDown(): void
    {
        $this->flushTestDatabases();

        parent::tearDown();
    }

    #[Test]
    public function every_connection_is_registered_when_the_cache_store_was_resolved_before_the_extender()
    {
        $this->flushTestDatabases();

        // As an extension's migration does when it writes to the cache while
        // being enabled, before the site's extenders are applied.
        $this->extend(new class() implements ExtenderInterface {
            public function extend(Container $container, ?Extension $extension = null): void
            {
                $container->make('cache.store');
            }
        });
        $this->registerRedis();

        $container = $this->app()->getContainer();
        $manager = $container->make(Factory::class);

        foreach (['fof.cache', 'default', 'fof.sessions', 'fof.settings'] as $connection) {
            $this->assertNotNull($manager->getConnectionConfig($connection), "connection [$connection] must be registered");
        }

        $this->assertNotNull($container->make(SettingsRepositoryInterface::class)->get('forum_title'));

        $cache = $container->make('cache.store');
        $cache->put('fof-redis-test', 'cached', 60);
        $this->assertSame('cached', $cache->get('fof-redis-test'));

        $session = $container->make('session.handler');
        $session->write('fof-redis-test', 'session-data');
        $this->assertSame('session-data', $session->read('fof-redis-test'));

        $this->assertSame(0, $container->make('flarum.queue.connection')->size());
    }
}
