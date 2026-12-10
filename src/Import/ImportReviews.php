<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Import;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;

/**
 * Carry the review import on: a few pages at a time, putting itself back on the
 * queue until every listing is read.
 *
 * Tries are unlimited, since each batch of pages is one, so the exceptions are
 * limited instead. The timeout leaves room for the pauses between the retries of
 * a refused read, which are longer than a worker's default timeout.
 *
 * A second run of the command may queue a second job. The overlap guard keeps
 * them from reading at once, and each carries on from the same saved places.
 */
#[Backoff(60)]
#[MaxExceptions(5)]
#[Timeout(300)]
#[Tries(0)]
final class ImportReviews implements ShouldQueue
{
    use Queueable;

    /** The pages read before the job hands the worker back. */
    public const int PAGES = 5;

    /** The seconds to wait after Google asks to slow down. */
    public const int SLOW_DOWN = 300;

    /** The seconds to wait after a day's quota is used up. */
    public const int QUOTA_USED = 3600;

    /**
     * Keep two workers from reading at once, so the pace of reads holds.
     *
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping)->releaseAfter(60)->expireAfter(900)];
    }

    public function handle(ReviewImport $import): void
    {
        try {
            // A queue that runs a job at once cannot take it back, so the whole import is read here
            do {
                $more = $import->read(self::PAGES, now()->toDateTimeImmutable());
            } while ($more && $this->job instanceof SyncJob);
        } catch (RateLimitedException $rateLimitedException) {
            // A queue that runs a job at once cannot wait either, so the caller is told
            if ($this->job instanceof SyncJob) {
                throw $rateLimitedException;
            }

            Log::warning('The review import is waiting: '.$rateLimitedException->getMessage());
            $this->release($rateLimitedException->daily ? self::QUOTA_USED : self::SLOW_DOWN);

            return;
        }

        if ($more) {
            $this->release();

            return;
        }

        $this->summarize($import->results());
    }

    /**
     * Log what the finished import counted, and each listing to follow up.
     *
     * @param  list<ListingResult>  $results  Every listing.
     */
    private function summarize(array $results): void
    {
        Log::info('The review import finished.', [
            'listings' => count($results),
            'seen' => array_sum(array_column($results, 'seen')),
            'retained' => array_sum(array_column($results, 'retained')),
            'skipped' => array_sum(array_column($results, 'skipped')),
            'unusable' => array_sum(array_column($results, 'unusable')),
        ]);

        foreach ($results as $result) {
            if ($result->status === ListingResult::FAILED) {
                Log::warning('The review import could not read '.$result->listing.': '.$result->reason);
            } elseif ($result->differs()) {
                Log::warning(sprintf('The review import saw %d reviews of %s, where Google counts %d.', $result->seen, $result->listing, $result->total));
            }
        }
    }
}
