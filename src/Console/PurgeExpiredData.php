<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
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
    public function handle(RetentionPolicy $retention): int
    {
        if ($retention->days() === null) {
            $this->info('Retention is not limited; nothing was purged.');

            return self::SUCCESS;
        }

        $now = now()->toDateTimeImmutable();

        // Only the features switched on have a store to purge
        if ($this->laravel->bound(ReviewStore::class)) {
            $this->info(sprintf('Review versions purged: %d', $this->laravel->make(ReviewStore::class)->purge($now)));
        }

        if ($this->laravel->bound(MetricStore::class)) {
            $this->info(sprintf('Daily metrics purged: %d', $this->laravel->make(MetricStore::class)->purge($now)));
        }

        return self::SUCCESS;
    }
}
