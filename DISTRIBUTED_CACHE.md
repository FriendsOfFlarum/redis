# Distributed Cache Invalidation

## Overview

When running multiple Flarum instances (pods/containers) with Redis cache, cache clearing on one instance needs to be propagated to all other instances. This feature automatically handles distributed cache invalidation.

## How It Works

### The Problem

When cache-affecting admin actions run — clearing cache via admin panel or `php flarum cache:clear`, enabling/disabling an extension, or saving settings:
1. **Pod A** clears its Redis cache (shared) ✅
2. **Pod A** clears its file caches (local) ✅
3. **Pods B, C, D** still have stale file caches ❌

This causes missing translations (raw `core.*` keys), stale assets, and other cache-related issues. Extension toggles and settings saves are especially insidious: Flarum core reacts to them with pod-local invalidation only and never dispatches `ClearingCache`, so without propagation the other pods stay stale until the next explicit cache clear.

### The Solution

**Automatic propagation using Redis Pub/Sub:**

1. When an invalidating action happens on Pod A:
   - `cache:clear` (CLI or admin Clear Cache button)
   - an extension is enabled or disabled
   - settings are saved in the admin panel
   Pod A performs its local invalidation and publishes a cache invalidation message to the Redis channel

2. Pod B subscriber receives the message:
   - Invalidates local file caches immediately

3. **Epoch backstop (synchronous):** Pod A also bumps a shared epoch value in Redis (`flarum:cache:version`). Before serving a request, each pod compares that epoch with the one it last applied (recorded in a pod-local file) and clears its local caches first when behind. This covers what pub/sub alone cannot:
   - a request racing the asynchronous message delivery (it can no longer rebuild shared assets from stale local state)
   - a message published while a pod's subscriber was down (pub/sub has no replay — the epoch is durable)

4. All pods stay synchronized: pub/sub is the fast path, the epoch check is the correctness guarantee

### What Gets Invalidated

An apply forgets cache entries rather than deleting the files they reference, with one exception (the locale catalogues):

- the file cache (`storage/cache`) — its core tenant is the serialized TextFormatter entry; core's own `Formatter::flush()` forgets just that key
- `storage/locale/*` — the compiled Symfony catalogues (and the in-memory translator catalogues). These are the only files an apply deletes: their names are not content-derived, so nothing else would detect staleness. The deletion has the same microsecond window (`is_file()` → `include`) that core's own `Extend\Locales` has on the acting pod. Their OPcache entries are invalidated too, as belt-and-braces — Symfony re-invalidates a catalogue when it rewrites it, and from the CLI subscriber the call is a no-op
- the shared settings cache (`flarum:settings`) and the resolved settings repository instance
- every compiled asset set is marked **dirty** (core's `RecompileFrontendAssets::markDirty()`), so core rebuilds it in place early in the next freshly-booted request

Deliberately **not** touched:

- `storage/formatter/*` — the generated renderer classes. This matches core's own runtime refresh (`Formatter::flush()` and the Formatter extender only forget the cache entry; `cache:clear` sweeps the files). The renderer class is autoloaded from its file *during* `unserialize()`; deleting it while another request is unserializing the cached formatter (a microsecond window) leaves that request with an incomplete object, and a method call on it throws `\Error`, which core's render guard does not catch. Residual, stated plainly: the class name is a hash of the generated code, so a rebuild after a config-neutral toggle rewrites the *same* file in place, non-atomically, and every concurrent request that misses the cache rebuilds it — OPcache normally serves the cached copy across that window
- `storage/views/*` — core deletes these on the acting pod when an extension that registers views is toggled, but other pods have nothing to fix: compiled views are keyed by the resolved source path and expire by source mtime, so they can only be stale if a template *source* changed, which toggles and settings saves never do
- the compiled frontend assets and `rev-manifest.json` — never flushed or rewritten by this extension; marking them dirty is core's own mechanism
- OPcache as a whole — no global `opcache_reset()`; it forced the whole php-fpm pool to recompile everything mid-traffic

## Architecture

### Components

1. **Publisher** (Redis)
   - Channel: `flarum:cache:invalidate`
   - Message: JSON with `timestamp`, `source`, `version`

2. **Subscriber** (`cache:subscribe` command)
   - Subscribes to the channel
   - Clears local caches immediately

### Performance

Pub/Sub itself has near-zero per-request overhead. The epoch backstop adds one Redis `GET` per request by default (sub-millisecond; this extension already performs a Redis GET per request for the settings cache). Set `check_interval` to throttle the check per pod — the throttle uses APCu when available; without APCu the check runs on every request regardless.

The epoch record is written to `<flarum root>/cache-epoch-<hostname>-<sapi>` — the base path must be writable by the web user. If it is not, the backstop disables itself and logs a warning (it never loops). The hostname suffix keeps records per pod even when the install root is a shared volume; the SAPI suffix lets php-fpm perform its own apply (OPcache is per process pool, so a CLI subscriber's invalidation does not reach php-fpm's). Now that the apply no longer resets OPcache globally, php-fpm's second apply buys little; collapsing the two is a possible follow-up.

An apply itself is not free. It drops the serialized formatter, so the next post-rendering requests on that pod rebuild it (concurrently — there is no lock), and it deletes the compiled catalogues, so the next requests recompile them. Every settings save triggers a full apply on every pod, although core itself reacts to a non-theme save with nothing pod-local; narrowing the `Saved` apply to the settings-cache forget it actually needs is a planned follow-up.

## Configuration

### Pub/Sub Configuration

Enable Pub/Sub auto-start and configure the channel via the Redis extender config:

```php
return [
    (new FoF\Redis\Extend\Redis([
        'host' => '127.0.0.1',
        'password' => null,
        'port' => 6379,
        'database' => 1,
        'pubsub' => [
            'enabled' => true,
            'autostart' => true,
            'channel' => 'flarum:cache:invalidate',
            'delay' => 0,
            'spawn_lock_ttl' => 300,
            // Seconds between per-worker epoch checks in the request middleware.
            // 0 (default) checks on every request — one Redis GET, sub-millisecond.
            'check_interval' => 0,
        ],
    ]))
];
```

Both Redis clients put the connection's key `prefix`, if one is set, in front of the channel name: with `'prefix' => 'flarum_'` the channel on the wire is `flarum_flarum:cache:invalidate`. Use that name when you inspect it with `redis-cli` (`PUBSUB NUMSUB`, `SUBSCRIBE`). `php flarum redis:info` shows it. Pass `--channel` to `cache:subscribe` without the prefix.

Before this was fixed, a predis subscriber with a prefix listened on the unprefixed channel and missed every message. After upgrading, restart any running `cache:subscribe` process, and remove a prefix added by hand to its `--channel` argument, or the subscriber will listen on a doubly prefixed channel.

## Requirements

### Required
- fof/redis installed and configured
- Redis connection available
- Multiple Flarum instances
- With `autostart`: Flarum's scheduler cron on each instance (see [Pub/Sub](#pubsub)); with a process manager running `php flarum cache:subscribe` instead, `autostart` off

### No Additional Requirements
- No special PHP extensions needed

## Deployment

### Enable Pub/Sub

1. Install/upgrade fof/redis
2. Enable `pubsub` config (see above)
3. Clear cache: `php flarum cache:clear`

### Testing

**Verify it's working:**

```bash
# On Pod A - clear cache
php flarum cache:clear

# On Pod B - check logs for subscriber message
docker logs <container> | grep "Cache Subscriber"

# Check Pod B's locale cache was cleared
ls -la storage/locale/
# Should be empty or regenerated
```

## Troubleshooting

### Cache not propagating?

**Check Redis connection:**
```bash
php flarum tinker
>>> resolve(\Illuminate\Contracts\Redis\Factory::class)->connection('fof.cache')->ping();
```


### Manual invalidation for testing

```php
// Force all instances to invalidate immediately
php flarum tinker
>>> resolve(\Illuminate\Contracts\Redis\Factory::class)->connection('fof.cache')->publish('flarum:cache:invalidate', json_encode(['timestamp' => time(), 'source' => 'manual', 'version' => time()]));
```

## Technical Details

### Pub/Sub

Pub/Sub provides near real-time cache invalidation across all containers. It requires a long-running subscriber process, which can be auto-started via configuration.

With `autostart`, a `php flarum` command (normally the scheduler's per-minute `php flarum schedule:run` cron) starts the subscriber when none is running. Web requests never start it: under PHP-FPM or CGI, PHP's own binary is the server binary, which cannot run `flarum cache:subscribe`. So set up [Flarum's scheduler](https://docs.flarum.org/scheduler) on each instance, or run `php flarum cache:subscribe` under your process manager.

If a process manager runs the subscriber, turn `autostart` off:

```php
'pubsub' => [
    'enabled' => true,
    'autostart' => false,
],
```

With `autostart` still on, any `php flarum` command (an entrypoint's `migrate`, the scheduler) can start a subscriber first, outside the process manager. The supervised `cache:subscribe` then finds it running and exits at once, and a process manager such as supervisord stops restarting a program that keeps exiting. Keep `enabled` set: without `autostart`, it is what turns pub/sub on.

### Why both push and pull?

Pub/sub is the fast path (millisecond propagation) but is asynchronous and has no replay: a message published while a pod's subscriber is down is lost forever, and a request racing the delivery can rebuild shared assets from stale local state. The per-request epoch check is the durable correctness guarantee — and compiled assets are never flushed by this extension: applying an epoch marks them dirty (core's own mechanism), and core rebuilds them in place early in the next request, after the pod's local state has been cleared.

### Race Conditions?

**Scenario:** Admin clears cache (or toggles an extension / saves settings) during high traffic

Pub/sub alone is not safe here: delivery is asynchronous, so a request landing on another pod inside the delivery window used to rebuild the shared compiled assets from that pod's still-stale locale catalogue — poisoning them for everyone until the next invalidation. Under constant traffic there is virtually always such a request.

**Safe now because:**
1. The epoch is written to Redis before the message is published
2. Each pod checks the epoch synchronously before serving a request and clears its local caches first when behind — a rebuild can no longer start from stale local state
3. Applying an epoch also re-flushes the compiled assets, so anything poisoned inside the tiny remaining in-flight window is erased as pods catch up
4. Applying an epoch also drops the shared settings cache, so a pre-change snapshot re-stored by a racing refill lives milliseconds, not the full TTL
5. Each pod applies independently and idempotently (no locks needed); the applied epoch is recorded per pod so nothing is cleared twice

**Residual window:** a request already past the epoch check when the invalidation lands can theoretically still write a stale artifact after the last pod catches up. This is a tens-of-milliseconds sliver, and any later invalidation event heals it.

## Future Improvements

Possible enhancements (not currently needed):

- [ ] Metrics/monitoring for cache propagation
- [ ] Admin UI indicator showing last sync time
- [ ] Subscriber heartbeat metrics
- [ ] Selective invalidation (only specific cache types)

## Credits

Developed to solve distributed cache coherency issues in horizontally scaled Flarum deployments running on Kubernetes/ECS.

**Architecture inspired by:**
- Laravel's `queue:restart` command (uses same polling pattern)
- Symfony's cache tagging system
- Redis as a shared coordination layer
