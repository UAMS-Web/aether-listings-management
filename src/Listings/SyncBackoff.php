<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/**
 * When a queued run that Google refused tries again, kept in the cache for the
 * dashboard to show. It only reports the wait: the queue is what keeps it.
 */
final readonly class SyncBackoff
{
    /** The cache key. */
    private const string KEY = 'gbp-listings:backed-off-until';

    /**
     * The latest Unix time a refused run waits until, or 0 when none waits.
     */
    public function until(): int
    {
        $until = Cache::get(self::KEY);

        // Some cache stores give a number back as text
        return is_numeric($until) ? (int) $until : 0;
    }

    /**
     * Record one run's wait. An earlier end than the one already recorded is left out.
     *
     * @param  int  $until  When the run tries again.
     */
    public function record(int $until): void
    {
        if ($until > $this->until()) {
            Cache::put(self::KEY, $until, Date::createFromTimestamp($until));
        }
    }
}
