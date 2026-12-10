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
#[Backoff(ImportReviews::RETRY_AFTER)]
#[MaxExceptions(ImportReviews::FAILURES)]
#[Timeout(ImportReviews::TIMEOUT)]
#[Tries(ImportReviews::TRIES)]
final class ImportReviews implements ShouldQueue
{
    use Queueable;

    /** The seconds before a failed run is tried again. */
    public const int RETRY_AFTER = 60;

    /** The failures after which the job is given up. */
    public const int FAILURES = 5;

    /** The seconds one run may take, the pauses between retries included. */
    public const int TIMEOUT = 300;

    /** No limit on tries. */
    public const int TRIES = 0;

    /** The pages read before the job hands the worker back. */
    public const int PAGES = 5;

    /** The seconds to wait after Google asks to slow down. */
    public const int SLOW_DOWN = 300;

    /** The seconds to wait after a day's quota is used up. */
    public const int QUOTA_USED = 3600;

    /**
     * Keep two workers from reading at once, so the pace of reads holds.
     *
     * A queue that runs the job at once cannot put a blocked job back, so there is
     * no guard there: a lock left by a killed run would skip the read in silence.
     *
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        if ($this->job instanceof SyncJob) {
            return [];
        }

        return [(new WithoutOverlapping)->releaseAfter(60)->expireAfter(900)];
    }

    public function handle(ReviewImport $import): void
    {
        try {
            // A queue that runs a job at once cannot take it back, so the whole import is read here
            $more = $import->read($this->job instanceof SyncJob ? PHP_INT_MAX : self::PAGES, now()->toDateTimeImmutable());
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
