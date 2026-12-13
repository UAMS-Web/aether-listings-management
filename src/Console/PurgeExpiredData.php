<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Console;

use DateTimeImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DatabaseMetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DatabaseReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\RetentionPolicy;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;

/**
 * Delete data fetched from Google that has been stored longer than the retention limit.
 */
#[Description('Delete Google Business Profile data stored longer than the retention limit')]
#[Signature('listings-management:purge')]
final class PurgeExpiredData extends Command
{
    /** The tables the purge deletes from. */
    private const string REVIEWS = 'listings_review_versions';

    private const string METRICS = 'listings_daily_metrics';

    private const string HISTORY = 'listings_reply_history';

    /**
     * Whether either storage table exists, whatever the switches say. A host with
     * no database it can reach counts as having none, and its log hears of that
     * once a day: expiry has stopped if there was data to purge.
     */
    public static function hasStoredData(): bool
    {
        try {
            return Schema::hasTable(self::REVIEWS) || Schema::hasTable(self::METRICS) || Schema::hasTable(self::HISTORY);
        } catch (Throwable $throwable) {
            if (Cache::add('listings-management:purge-unreachable', $throwable::class, now()->addDay())) {
                report($throwable);
            }

            return false;
        }
    }

    public function handle(RetentionPolicy $retention, ReplyHistory $history): int
    {
        $now = now()->toDateTimeImmutable();
        // The reply history has its own limit, whatever the limit on Google's data is
        $result = $this->purgeHistory($history, $now);

        if ($retention->days() === null) {
            $this->info('Retention of Google data is not limited; none of it was purged.');

            return $result;
        }

        $stores = [
            'Review versions' => [ReviewStore::class, DatabaseReviewStore::class, self::REVIEWS],
            'Daily metrics' => [MetricStore::class, DatabaseMetricStore::class, self::METRICS],
        ];

        foreach ($stores as $label => [$contract, $database, $table]) {
            // One store failing must not leave the other's data past the limit
            try {
                $bound = $this->laravel->bound($contract);

                // A feature switched off again keeps its table, and its data is still limited
                if (! $bound && ! Schema::hasTable($table)) {
                    continue;
                }

                $this->info(sprintf('%s purged: %d', $label, $this->laravel->make($bound ? $contract : $database)->purge($now)));
            } catch (Throwable $exception) {
                report($exception);
                $this->error(sprintf('%s could not be purged: %s', $label, $exception->getMessage()));
                $result = self::FAILURE;
            }
        }

        return $result;
    }

    private function purgeHistory(ReplyHistory $history, DateTimeImmutable $now): int
    {
        try {
            if ($history->days() !== null) {
                $this->info(sprintf('Reply history purged: %d', $history->purge($now)));
            }
        } catch (Throwable $throwable) {
            report($throwable);
            $this->error(sprintf('Reply history could not be purged: %s', $throwable->getMessage()));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
