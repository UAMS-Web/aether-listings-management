<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Performance;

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
 * Carry a metrics run on: a few listings at a time, putting itself back on the
 * queue until every listing is read.
 *
 * Tries are unlimited, since each batch of listings is one, so the exceptions are
 * limited instead. The timeout leaves room for the pauses between the retries of
 * a refused read.
 */
#[Backoff(SyncMetrics::RETRY_AFTER)]
#[MaxExceptions(SyncMetrics::FAILURES)]
#[Timeout(SyncMetrics::TIMEOUT)]
#[Tries(SyncMetrics::TRIES)]
final class SyncMetrics implements ShouldQueue
{
    use Queueable;

    /** The seconds before a failed run is tried again. */
    public const int RETRY_AFTER = 60;

    /** The failures after which the job is given up. */
    public const int FAILURES = 5;

    /** The seconds one run may take; a first read stores thousands of figures a listing. */
    public const int TIMEOUT = 300;

    /** No limit on tries. */
    public const int TRIES = 0;

    /** The listings read before the job hands the worker back. */
    public const int LISTINGS = 5;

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

    public function handle(MetricSync $metrics): void
    {
        try {
            // A queue that runs a job at once cannot take it back, so every listing is read here
            $more = $metrics->read($this->job instanceof SyncJob ? PHP_INT_MAX : self::LISTINGS, now()->toDateTimeImmutable());
        } catch (RateLimitedException $rateLimitedException) {
            // A queue that runs a job at once cannot wait either, so the caller is told
            if ($this->job instanceof SyncJob) {
                throw $rateLimitedException;
            }

            Log::warning('The metrics run is waiting: '.$rateLimitedException->getMessage());
            $this->release($rateLimitedException->daily ? self::QUOTA_USED : self::SLOW_DOWN);

            return;
        }

        if ($more) {
            $this->release();

            return;
        }

        $this->summarize($metrics->results());
    }

    /**
     * Log how the finished run went, and each listing to follow up.
     *
     * @param  list<array{listing: string, status: string, readThrough: string, reason: string}>  $results  Every listing.
     */
    private function summarize(array $results): void
    {
        Log::info('The metrics run finished.', ['listings' => count($results)]);

        foreach ($results as $result) {
            if ($result['status'] !== MetricSync::DONE) {
                Log::warning('The metrics of '.$result['listing'].' are '.$result['status'].': '.$result['reason']);
            }
        }
    }
}
