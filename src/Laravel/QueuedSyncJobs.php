<?php

declare(strict_types=1);

// cspell:ignore lrange zrange zrangebyscore withscores

namespace UAMSWeb\Aether\People\ListingsManagement\Laravel;

use Exception;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisClusterConnection;
use Illuminate\Redis\Connections\PredisClusterConnection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncListingEntry;

/**
 * The sync's jobs on the configured queue, read from the driver without taking
 * any. The database driver and a single Redis server can be read this way.
 */
final readonly class QueuedSyncJobs
{
    /**
     * @return ?array{waiting: list<int>, running: int} When each waiting job may start, and how many are being
     *                                                  run; null where the queue cannot be read.
     */
    public function read(): ?array
    {
        $connection = Values::str(config('aether-listings-management.sync.queue.connection')) ?: null;
        $queue = Values::str(config('aether-listings-management.sync.queue.name')) ?: null;

        try {
            $driver = Queue::connection($connection);

            if ($driver instanceof DatabaseQueue) {
                return self::database($driver, $queue);
            }

            return $driver instanceof RedisQueue ? self::redis($driver, $queue) : null;
        } catch (Exception $exception) {
            // A dashboard must still load with the queue down or not yet migrated
            Log::warning('Listing sync queue could not be read.', ['connection' => $connection, 'error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * @return array{waiting: list<int>, running: int}
     */
    private static function database(DatabaseQueue $driver, ?string $queue): array
    {
        $config = 'queue.connections.'.$driver->getConnectionName();
        $table = Values::str(config($config.'.table')) ?: 'jobs';
        $retryAfter = config($config.'.retry_after', 60);
        $now = now()->getTimestamp();
        $waiting = [];
        $running = 0;

        foreach ($driver->getDatabase()->table($table)->where('queue', $driver->getQueue($queue))->cursor() as $row) {
            $job = (array) $row;

            if (! self::isSync($job['payload'] ?? null)) {
                continue;
            }

            $reserved = $job['reserved_at'] ?? null;

            // A job reserved that long ago was lost by its worker, and may be run again
            if ($reserved === null || (is_numeric($retryAfter) && self::time($reserved) <= $now - (int) $retryAfter)) {
                $waiting[] = self::time($job['available_at'] ?? null);
            } else {
                $running++;
            }
        }

        return ['waiting' => $waiting, 'running' => $running];
    }

    /**
     * @return ?array{waiting: list<int>, running: int} Null on a cluster, whose keys the driver does not name.
     */
    private static function redis(RedisQueue $driver, ?string $queue): ?array
    {
        $redis = $driver->getConnection();

        if ($redis instanceof PhpRedisClusterConnection || $redis instanceof PredisClusterConnection) {
            return null;
        }

        $key = $driver->getQueue($queue);
        // A job in the plain list may start now
        $waiting = array_map(static fn (mixed $payload): int => 0, self::syncOnly(Values::arr($redis->command('lrange', [$key, 0, -1]))));

        foreach (self::scored($redis, $key.':delayed') as $payload => $score) {
            if (self::isSync($payload)) {
                $waiting[] = self::time($score);
            }
        }

        $running = 0;
        $now = now()->getTimestamp();

        // The score of a reserved job is when its worker is given up on
        foreach (self::scored($redis, $key.':reserved') as $payload => $score) {
            if (! self::isSync($payload)) {
                continue;
            }

            if (self::time($score) > $now) {
                $running++;
            } else {
                $waiting[] = 0;
            }
        }

        return ['waiting' => array_values($waiting), 'running' => $running];
    }

    /**
     * @return array<array-key, mixed> The members of a sorted set, each with its score.
     */
    private static function scored(Connection $redis, string $key): array
    {
        return Values::arr($redis->command('zrangebyscore', [$key, '-inf', '+inf', ['withscores' => true]]));
    }

    /**
     * @param  array<array-key, mixed>  $payloads
     * @return array<array-key, mixed> The payloads of the sync's jobs.
     */
    private static function syncOnly(array $payloads): array
    {
        return array_filter($payloads, self::isSync(...));
    }

    private static function isSync(mixed $payload): bool
    {
        return (Values::arr(json_decode(Values::str($payload), true))['displayName'] ?? null) === SyncListingEntry::class;
    }

    private static function time(mixed $time): int
    {
        return is_numeric($time) ? (int) $time : 0;
    }
}
