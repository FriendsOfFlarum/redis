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
use Flarum\Foundation\Event\ClearingCache;
use Flarum\Foundation\Paths;
use Flarum\Testing\integration\ConsoleTestCase;
use FoF\Redis\Extend\Redis;
use FoF\Redis\Overrides\RedisManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Redis\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Both clients prefix PUBLISH and SUBSCRIBE channels with the connection's key prefix.
 */
class PubSubPrefixTest extends ConsoleTestCase
{
    use RedisTestConfig;

    private const PREFIX = 'pfxtest:';

    /** Pub/sub ignores database numbers, so a per-run channel keeps tests off any live forum's. */
    private string $channel;

    /** @var array<int, array{0: resource, 1: array}> */
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->channel = 'pfxtest:invalidate:'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as [$proc, $pipes]) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            if (is_resource($proc)) {
                proc_terminate($proc, 9);
                proc_close($proc);
            }
        }

        @array_map('unlink', glob($this->app()->getContainer()->make(Paths::class)->base.'/cache-epoch-*') ?: []);
        $this->flushTestDatabases();

        parent::tearDown();
    }

    public static function drivers(): array
    {
        return extension_loaded('redis') ? [['phpredis'], ['predis']] : [['predis']];
    }

    private function registerPrefixedRedis(string $driver): void
    {
        // Bindings only binds the manager when none exists, so this picks the driver under test.
        $this->extend(new class($driver) implements ExtenderInterface {
            public function __construct(private string $driver)
            {
            }

            public function extend(Container $container, ?Extension $extension = null): void
            {
                $container->singleton(RedisManager::class, fn ($app) => new RedisManager($app, $this->driver, []));
                $container->alias(RedisManager::class, Factory::class);
            }
        });

        $config = $this->redisConfig();
        $config['prefix'] = self::PREFIX;
        $config['pubsub'] = ['enabled' => true, 'autostart' => false, 'channel' => $this->channel];

        $this->extend(
            (new Redis($config))
                ->useDatabaseWith('cache', $this->testCacheDb)
                ->useDatabaseWith('queue', $this->testQueueDb)
                ->useDatabaseWith('session', $this->testSessionDb)
                ->useDatabaseWith('settings', $this->testSettingsDb)
        );
    }

    private function connectionParams(): array
    {
        return array_filter($this->redisConfig(), fn ($value) => $value !== null);
    }

    private function spawn(string $code): array
    {
        $prelude = sprintf(
            'require %s; $p = json_decode(getenv("PFXTEST_REDIS"), true);',
            var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true)
        );

        $proc = proc_open(
            [PHP_BINARY, '-r', $prelude.$code],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            null,
            getenv() + ['PFXTEST_REDIS' => json_encode($this->connectionParams())]
        );
        $this->assertIsResource($proc);
        stream_set_blocking($pipes[1], false);

        return $this->processes[] = [$proc, $pipes];
    }

    private function readUntil(array $process, string $needle, float $seconds): string
    {
        $output = '';
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline && !str_contains($output, $needle)) {
            $output .= (string) stream_get_contents($process[1][1]);
            usleep(50_000);
        }

        return $output;
    }

    #[Test]
    #[DataProvider('drivers')]
    public function the_subscriber_listens_on_the_prefixed_channel(string $driver)
    {
        $this->registerPrefixedRedis($driver);

        // Alternating channels lets a subscriber on the bare one exit too. The subscriber has no read
        // timeout, so after 20s the publisher closes the test database's pub/sub connections opened
        // since this point, making the command fail rather than hang the suite.
        $since = (new \Predis\Client($this->connectionParams()))->executeRaw(['CLIENT', 'ID']);
        $message = json_encode(['source' => 'test', 'version' => 1]);
        $publisher = $this->spawn(sprintf(
            '$c = new Predis\Client($p); $end = microtime(true) + 20;'
            .'while (microtime(true) < $end) { if ($c->publish(%1$s, %3$s) > 0) { echo "delivered-prefixed\n"; exit; }'
            .'if ($c->publish(%2$s, %3$s) > 0) { echo "delivered-bare\n"; exit; } usleep(100000); }'
            .'$list = $c->executeRaw(["CLIENT", "LIST", "TYPE", "pubsub"]);'
            .'foreach (is_string($list) ? explode("\n", $list) : [] as $line) {'
            .'if (preg_match("/\\bid=(\\d+)\\b.*\\bdb=(\\d+)\\b/", $line, $m) && $m[1] > %4$d && $m[2] == %5$d) { $c->executeRaw(["CLIENT", "KILL", "ID", $m[1]]); } }'
            .'echo "timed-out\n";',
            var_export(self::PREFIX.$this->channel, true),
            var_export($this->channel, true),
            var_export($message, true),
            (int) $since,
            $this->testCacheDb
        ));

        $this->runCommand(['command' => 'cache:subscribe', '--once' => true]);

        $this->assertStringContainsString('delivered-prefixed', $this->readUntil($publisher, "\n", 2.0));
    }

    #[Test]
    #[DataProvider('drivers')]
    public function cache_clears_publish_on_the_prefixed_channel(string $driver)
    {
        $this->registerPrefixedRedis($driver);

        $subscriber = $this->spawn(sprintf(
            '$c = new Predis\Client($p + ["read_write_timeout" => 30]);'
            .'$l = $c->pubSubLoop(); $l->subscribe(%s);'
            .'foreach ($l as $m) { if ($m->kind === "subscribe") { echo "ready\n"; } elseif ($m->kind === "message") { echo "received\n"; exit; } }',
            var_export(self::PREFIX.$this->channel, true)
        ));
        $this->assertStringContainsString('ready', $this->readUntil($subscriber, 'ready', 5.0));

        $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new ClearingCache());

        $this->assertStringContainsString('received', $this->readUntil($subscriber, 'received', 5.0));
    }

    #[Test]
    #[DataProvider('drivers')]
    public function redis_info_counts_a_subscriber_on_the_prefixed_channel(string $driver)
    {
        $this->registerPrefixedRedis($driver);

        $subscriber = $this->spawn(sprintf(
            '$c = new Predis\Client($p + ["read_write_timeout" => 30]);'
            .'$l = $c->pubSubLoop(); $l->subscribe(%s); foreach ($l as $m) { if ($m->kind === "subscribe") { echo "ready\n"; } }',
            var_export(self::PREFIX.$this->channel, true)
        ));
        $this->assertStringContainsString('ready', $this->readUntil($subscriber, 'ready', 5.0));

        $output = $this->runCommand(['command' => 'redis:info']);

        $this->assertStringContainsString('Pub/sub channel: '.self::PREFIX.$this->channel, $output);
        $this->assertMatchesRegularExpression('/Pub\/sub subscribers:\s+[1-9]/', $output);
    }
}
