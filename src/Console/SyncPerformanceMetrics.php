<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Performance\MetricSync;
use UAMSWeb\Aether\People\ListingsManagement\Performance\SyncMetrics;

/**
 * Queue the reading of every synced listing's daily metrics.
 */
#[Description('Store the daily performance metrics of every synced Google Business Profile listing')]
#[Signature('listings-management:sync-metrics
    {--backfill : Ask again for every day Google still returns}
    {--report : Show where each listing stands and queue nothing}')]
final class SyncPerformanceMetrics extends Command
{
    public function handle(): int
    {
        // Both come from the site, so a missing one is named instead of failing to resolve
        foreach ([Transport::class, ReviewListingLookup::class] as $contract) {
            if (! $this->laravel->bound($contract)) {
                $this->error('The site has not bound '.$contract.', so no metrics can be read.');

                return self::FAILURE;
            }
        }

        $metrics = $this->laravel->make(MetricSync::class);

        if ($this->option('report')) {
            $this->table(['Listing', 'Status', 'Read through', 'Note'], $metrics->results());

            return self::SUCCESS;
        }

        $status = self::SUCCESS;

        try {
            $plan = $metrics->plan($this->option('backfill') === true);

            foreach ($plan->refused as $account => $reason) {
                $this->error('The listings of '.$account.' could not be read: '.$reason);
                $status = self::FAILURE;
            }

            $this->info(sprintf('Listings to read: %d. Left out as not synced: %d.', $plan->listings, $plan->unmatched));

            if ($plan->listings > 0) {
                // Only a queue that runs the job at once can fail here
                SyncMetrics::dispatch();
                $this->info('The metrics run is queued.');
            }
        } catch (ApiException $apiException) {
            $this->error($apiException->getMessage());

            return self::FAILURE;
        }

        return $status;
    }
}
