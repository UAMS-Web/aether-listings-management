<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Console;

use DateTimeImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\Import\ReviewSweep;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;

/**
 * Recover the review updates a notification missed, and delete the reviews Google has removed.
 */
#[Description('Sweep every synced Google Business Profile listing for review updates and removals')]
#[Signature('listings-management:sweep-reviews
    {--pages=200 : The most pages of reviews to read in this run}
    {--report : Show where each listing stands and read nothing}')]
final class SweepListingReviews extends Command
{
    public function handle(): int
    {
        // The add-on binds both, so one is missing only where the site removed it
        foreach ([Transport::class, ReviewListingLookup::class] as $contract) {
            if (! $this->laravel->bound($contract)) {
                $this->error('The site has not bound '.$contract.', so nothing can be swept.');

                return self::FAILURE;
            }
        }

        $sweep = $this->laravel->make(ReviewSweep::class);

        if ($this->option('report')) {
            $this->table(['Listing', 'Status', 'Covered to', 'Recovered', 'Removed', 'Inconclusive', 'Note'], $sweep->results());

            return self::SUCCESS;
        }

        $now = DateTimeImmutable::createFromInterface(Date::now());
        $status = self::SUCCESS;

        try {
            $plan = $sweep->start($now);

            if ($plan !== null) {
                foreach ($plan->refused as $account => $reason) {
                    $this->error('The listings of '.$account.' could not be read: '.$reason);
                    $status = self::FAILURE;
                }

                $this->info(sprintf('Listings to sweep: %d. Left out as not synced: %d.', $plan->listings, $plan->unmatched));
            }

            $more = $sweep->read(max(1, (int) $this->option('pages')), $now);
            $this->info($more ? 'The sweep is not finished; the next run carries on.' : 'The sweep is finished for today.');
        } catch (ApiException $apiException) {
            $this->error($apiException->getMessage());

            return self::FAILURE;
        }

        return $status;
    }
}
