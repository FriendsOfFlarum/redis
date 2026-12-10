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

namespace FoF\Redis\Overrides;

use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Redis\RedisManager as IlluminateManager;
use Illuminate\Support\Arr;
use Predis\Client;
use Predis\Connection\Parameters;
use Predis\Connection\Replication\MasterSlaveReplication;
use Predis\Connection\Replication\SentinelReplication;
use Predis\Retry\Retry;
use Predis\Retry\Strategy\ExponentialBackoff;

class RedisManager extends IlluminateManager
{
    /**
     * @var array<string, array>
     */
    protected $replicated = [];

    public function addConnection(string $name, array $config)
    {
        if (Arr::get($config, 'options.replication')) {
            unset($this->config[$name]);
            $this->replicated[$name] = $config;
        } else {
            unset($this->replicated[$name]);
            $this->config[$name] = $config;
        }

        return $this;
    }

    public function getConnectionConfig(string $name = 'default'): ?array
    {
        return $this->config[$name] ?? $this->replicated[$name] ?? null;
    }

    public function resolve($name = null)
    {
        $name = $name ?: 'default';

        if (isset($this->replicated[$name])) {
            return $this->resolveReplicated($this->replicated[$name]);
        }

        return parent::resolve($name);
    }

    /**
     * Laravel's connectors never pass a connection's `options` (so `replication` and `service`)
     * to predis, Laravel 8's cluster flushdb() needs predis 1, and Laravel has no phpredis
     * Sentinel support, so replication goes through predis directly, whichever driver is in use.
     */
    protected function resolveReplicated(array $config): PredisConnection
    {
        $options = Arr::pull($config, 'options', []);

        // Sentinels reject SELECT and have credentials of their own, so the database and
        // credentials are defaults for the data nodes predis is pointed to.
        $sentinel = array_filter([
            'username' => Arr::pull($options, 'sentinel_username'),
            'password' => Arr::pull($options, 'sentinel_password'),
        ]) + Arr::only($config, ['scheme', 'ssl', 'timeout']);

        $nodes = array_map(function ($node) use ($sentinel) {
            if (!is_array($node)) {
                $node = Parameters::parse(strpos($node, '://') !== false ? $node : "tcp://$node");
            }

            return $node + $sentinel;
        }, Arr::pull($options, 'sentinels') ?? [Arr::only($config, ['host', 'port', 'path', 'role', 'alias'])]);

        $options['parameters'] = array_merge(
            // Without a retry policy predis falls back to 20 uncapped exponential retries on a sentinel
            // failure, which can hold a request for days while the master is down.
            ['retry' => new Retry(new ExponentialBackoff(100000, 1000000), 3)],
            $options['parameters'] ?? [],
            // The per-service database from useDatabaseWith() must win over a shared default.
            Arr::only($config, ['scheme', 'ssl', 'timeout', 'read_write_timeout', 'persistent', 'database', 'username', 'password'])
        );

        if (isset($config['prefix'])) {
            $options['prefix'] = $config['prefix'];
        }

        $client = new Client($nodes, $options);
        $replication = $client->getConnection();

        // Keep every command on the master: replica reads can be stale (sessions, settings
        // read-modify-write), and predis refuses INFO when it may pick a replica.
        if ($replication instanceof SentinelReplication || $replication instanceof MasterSlaveReplication) {
            $replication->getReplicationStrategy()->disableLoadBalancing();
        }

        return new PredisConnection($client);
    }
}
