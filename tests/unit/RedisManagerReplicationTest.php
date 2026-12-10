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

namespace FoF\Redis\Tests\unit;

use FoF\Redis\Configuration;
use FoF\Redis\Overrides\RedisManager;
use Illuminate\Container\Container;
use Illuminate\Redis\Connections\PredisConnection;
use PHPUnit\Framework\TestCase;
use Predis\Connection\Replication\SentinelReplication;

class RedisManagerReplicationTest extends TestCase
{
    private function sentinelConfig(): array
    {
        return Configuration::make([
            'host'     => 'sentinel.internal',
            'port'     => 26379,
            'password' => 'secret',
            'database' => 1,
            'prefix'   => 'forum:',
            'options'  => [
                'replication' => 'sentinel',
                'service'     => 'mymaster',
            ],
        ])->useDatabaseWith('cache', 3)->for('cache')->toArray();
    }

    public static function drivers(): array
    {
        return [['predis'], ['phpredis']];
    }

    /**
     * @test
     *
     * @dataProvider drivers
     */
    public function replication_config_resolves_to_a_predis_sentinel_client(string $driver)
    {
        $manager = new RedisManager(new Container(), $driver, []);
        $manager->addConnection('fof.cache', $this->sentinelConfig());

        // Predis connects lazily, so no server is needed to inspect the client.
        $connection = $manager->connection('fof.cache');

        $this->assertInstanceOf(PredisConnection::class, $connection);

        $client = $connection->client();
        $replication = $client->getConnection();

        $this->assertInstanceOf(SentinelReplication::class, $replication);
        $this->assertSame('forum:', $client->getOptions()->prefix->getPrefix());
    }

    /**
     * @test
     */
    public function database_and_password_go_to_the_data_nodes_not_the_sentinel()
    {
        $manager = new RedisManager(new Container(), 'predis', []);
        $manager->addConnection('fof.cache', $this->sentinelConfig());

        $client = $manager->connection('fof.cache')->client();
        $defaults = $client->getOptions()->parameters;

        $this->assertSame(3, $defaults['database']);
        $this->assertSame('secret', $defaults['password']);

        /** @var SentinelReplication $replication */
        $replication = $client->getConnection();
        $sentinel = $replication->getSentinelConnection()->getParameters();

        $this->assertSame('sentinel.internal', $sentinel->host);
        $this->assertSame(26379, $sentinel->port);
        $this->assertNull($sentinel->database);
        $this->assertNull($sentinel->password);
    }

    /**
     * @test
     */
    public function every_command_stays_on_the_master()
    {
        $manager = new RedisManager(new Container(), 'predis', []);
        $manager->addConnection('fof.cache', $this->sentinelConfig());

        /** @var SentinelReplication $replication */
        $replication = $manager->connection('fof.cache')->client()->getConnection();
        $strategy = $replication->getReplicationStrategy();

        $this->assertFalse($strategy->isReadOperation(new \Predis\Command\RawCommand('GET', ['key'])));
        // Predis refuses INFO in replication mode only while it may route reads to a replica.
        $this->assertFalse($strategy->isReadOperation(new \Predis\Command\RawCommand('INFO', [])));
    }

    /**
     * @test
     */
    public function the_service_database_wins_over_a_shared_default_and_retries_are_bounded()
    {
        $config = $this->sentinelConfig();
        $config['options']['parameters'] = ['database' => 9, 'read_write_timeout' => 5];

        $manager = new RedisManager(new Container(), 'predis', []);
        $manager->addConnection('fof.cache', $config);

        $defaults = $manager->connection('fof.cache')->client()->getOptions()->parameters;

        $this->assertSame(3, $defaults['database']);
        $this->assertSame(5, $defaults['read_write_timeout']);
        $this->assertInstanceOf(\Predis\Retry\Retry::class, $defaults['retry']);
        $this->assertSame(3, $defaults['retry']->getRetries());
    }

    /**
     * @test
     */
    public function several_sentinels_and_sentinel_credentials_can_be_configured()
    {
        $config = $this->sentinelConfig();
        $config['options']['sentinels'] = ['tcp://s1.internal:26379', 's2.internal:26380', ['host' => 's3.internal', 'port' => 26381]];
        $config['options']['sentinel_password'] = 'sentinel-secret';

        $manager = new RedisManager(new Container(), 'predis', []);
        $manager->addConnection('fof.cache', $config);

        /** @var SentinelReplication $replication */
        $replication = $manager->connection('fof.cache')->client()->getConnection();
        $sentinels = (fn () => $this->sentinels)->call($replication);

        $this->assertSame(
            [['s1.internal', 26379], ['s2.internal', 26380], ['s3.internal', 26381]],
            array_map(fn ($s) => [$s['host'], (int) $s['port']], $sentinels)
        );
        $this->assertSame(['sentinel-secret'], array_unique(array_column($sentinels, 'password')));
        $this->assertSame('sentinel-secret', $replication->getSentinelConnection()->getParameters()->password);
    }

    /**
     * @test
     */
    public function registering_a_name_again_replaces_its_previous_mode()
    {
        $manager = new RedisManager(new Container(), 'predis', []);
        $manager->addConnection('fof.cache', $this->sentinelConfig());
        $manager->addConnection('fof.cache', ['host' => '127.0.0.1', 'port' => 6379, 'database' => 2]);

        $this->assertNotInstanceOf(SentinelReplication::class, $manager->connection('fof.cache')->client()->getConnection());
        $this->assertArrayNotHasKey('options', $manager->getConnectionConfig('fof.cache'));
    }

    /**
     * @test
     */
    public function config_without_replication_uses_laravels_connector()
    {
        $manager = new RedisManager(new Container(), 'predis', []);
        $manager->addConnection('fof.cache', ['host' => '127.0.0.1', 'port' => 6379, 'database' => 2]);

        $client = $manager->connection('fof.cache')->client();

        $this->assertNotInstanceOf(SentinelReplication::class, $client->getConnection());
        $this->assertSame(2, (int) $client->getConnection()->getParameters()->database);
    }
}
