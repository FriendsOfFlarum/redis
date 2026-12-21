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

namespace FoF\Redis\Provides;

use FoF\Redis\Configuration;
use FoF\Redis\Overrides\RedisManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Redis\Factory;

abstract class Provider
{
    abstract public function __invoke(Configuration $configuration, Container $container): void;

    /**
     * @param array<string, mixed> $config
     */
    protected function addConnection(Container $container, string $name, array $config): void
    {
        $container->resolving(Factory::class, function (Factory $manager) use ($name, $config) {
            /** @var RedisManager $manager */
            $manager->addConnection($name, $config);
        });

        // That callback never runs for a manager that already exists, as when
        // something resolved the cache store before this extender ran.
        if ($container->resolved(Factory::class)) {
            /** @var RedisManager $manager */
            $manager = $container->make(Factory::class);
            $manager->addConnection($name, $config);
        }
    }
}
