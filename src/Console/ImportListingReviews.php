<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\Import\ImportReviews;
use UAMSWeb\Aether\People\ListingsManagement\Import\ListingResult;
use UAMSWeb\Aether\People\ListingsManagement\Import\ReviewImport;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;

/**
 * Start or carry on the import of the reviews every synced listing already has.
 */
#[Description('Import the reviews already on every synced Google Business Profile listing')]
#[Signature('listings-management:import-reviews
    {--fresh : Start again, even when the last import is unfinished}
    {--report : Show where the import stands and queue nothing}')]
final class ImportListingReviews extends Command
{
    public function handle(): int
    {
        // Both come from the site, so a missing one is named instead of failing to resolve
        foreach ([Transport::class, ReviewListingLookup::class] as $contract) {
            if (! $this->laravel->bound($contract)) {
                $this->error('The site has not bound '.$contract.', so nothing can be imported.');

                return self::FAILURE;
            }
        }

        $import = $this->laravel->make(ReviewImport::class);

        if ($this->option('report')) {
            $this->report($import->results());

            return self::SUCCESS;
        }

        $status = self::SUCCESS;

        if ($this->option('fresh') || ! $import->unfinished()) {
            try {
                $plan = $import->plan();
            } catch (ApiException $apiException) {
                $this->error($apiException->getMessage());

                return self::FAILURE;
            }

            foreach ($plan->refused as $account => $reason) {
                $this->error('The listings of '.$account.' could not be read: '.$reason);
                $status = self::FAILURE;
            }

            $this->info(sprintf('Listings to import: %d. Left out as not synced: %d.', $plan->listings, $plan->unmatched));

            // The last import was kept, and this run does not carry it on
            if ($plan->listings === 0 && $plan->refused !== []) {
                return self::FAILURE;
            }
        } else {
            $this->info('Carrying on the unfinished import.');
        }

        if ($import->unfinished()) {
            // Only a queue that runs the job at once can fail here
            try {
                ImportReviews::dispatch();
            } catch (ApiException $apiException) {
                $this->error($apiException->getMessage());

                return self::FAILURE;
            }

            $this->info('The import is queued.');
        }

        return $status;
    }

    /**
     * Show each listing's counts.
     *
     * @param  list<ListingResult>  $results  Every listing.
     */
    private function report(array $results): void
    {
        $rows = array_map(static fn (ListingResult $result): array => [
            $result->listing,
            $result->status,
            $result->total ?? '-',
            $result->seen,
            $result->retained,
            $result->skipped,
            $result->unusable,
            $result->reason ?? ($result->differs() ? 'count differs' : ''),
        ], $results);

        $this->table(['Listing', 'Status', 'Google', 'Seen', 'Retained', 'Skipped', 'Unusable', 'Note'], $rows);
    }
}
