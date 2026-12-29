<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Laravel;

use DateTimeImmutable;
use Illuminate\Contracts\Cache\Repository;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;

/**
 * Keeps the create quota in the application's cache, so it outlives a job.
 *
 * The add-on binds it where the site binds no store. The cache has to be one
 * that every worker shares and that is not cleared on each deploy, or the day's
 * count starts again. The database and Redis stores add one atomically. The file
 * store does not, so there two runs that overlap can count one create for two.
 *
 * A cache clear resets the count and the pause. That is accepted: the count only paces creates under Google's own
 * limit, and a refusal sets the pause again. What stops a duplicate create is the listing's name, which the sync
 * keeps in `ListingRecords`, not here.
 */
final readonly class CacheCreateQuotaStore implements CreateQuotaStore
{
    /** The key of the pause. */
    private const string PAUSE = 'gbp-listings:create-pause';

    /** The key of one day's count, before the day. */
    private const string CREATES = 'gbp-listings:creates:';

    /** How long one day's count is kept, in seconds: nine days, so the dashboard can show the last seven. */
    private const int KEPT_FOR = 777600;

    public function __construct(private Repository $cache) {}

    public function pausedUntil(): int
    {
        return $this->number(self::PAUSE);
    }

    public function pauseUntil(int $time): void
    {
        $this->cache->put(self::PAUSE, $time, new DateTimeImmutable('@'.$time));
    }

    public function created(string $day): int
    {
        return $this->number(self::CREATES.$day);
    }

    public function recordCreate(string $day): void
    {
        $this->cache->add(self::CREATES.$day, 0, self::KEPT_FOR);
        $this->cache->increment(self::CREATES.$day);
    }

    /**
     * A stored number, which some cache stores give back as text.
     */
    private function number(string $key): int
    {
        $value = $this->cache->get($key);

        return is_numeric($value) ? (int) $value : 0;
    }
}
