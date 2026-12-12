<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Performance;

use DateTimeImmutable;
use DateTimeZone;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\PerformanceGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Import\SyncedListings;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DailyMetric;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\MetricSyncRecord;

/**
 * Read every synced listing's daily metrics into the store.
 *
 * A listing read for the first time gets every day Google still returns. After
 * that, each read starts two weeks before the day the last complete one reached,
 * which picks up late and revised days, and any a missed run left behind.
 */
final readonly class MetricSync
{
    /** A listing still to be read. */
    public const string PENDING = 'pending';

    /** Every metric and day asked for came back. */
    public const string DONE = 'done';

    /** Google left out a metric or a day, so the next run asks again from the same place. */
    public const string INCOMPLETE = 'incomplete';

    /** Google refused the listing. */
    public const string FAILED = 'failed';

    /** The current daily metrics; the two Google deprecated are not asked for. */
    public const array METRICS = [
        'BUSINESS_IMPRESSIONS_DESKTOP_MAPS',
        'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH',
        'BUSINESS_IMPRESSIONS_MOBILE_MAPS',
        'BUSINESS_IMPRESSIONS_MOBILE_SEARCH',
        'BUSINESS_DIRECTION_REQUESTS',
        'CALL_CLICKS',
        'WEBSITE_CLICKS',
        'MESSAGING_CLICKS',
        'BUSINESS_BOOKINGS',
        'BUSINESS_FOOD_MENU_CLICKS',
    ];

    /** How far back a listing's first read asks, well past what Google was seen to keep. */
    private const string BACKFILL = '-5 years';

    /**
     * How far before the last day reached each later read starts. Google was seen
     * to be 3 to 6 days behind, so two weeks leaves room for a slow spell: a day
     * not yet processed reads as zero, and is only found by asking again.
     */
    private const string REREAD = '-13 days';

    /** The refusals in a row after which a listing is given up until the next run. */
    public const int MOST_REFUSALS = 5;

    /**
     * How far back a zero is believed. Google was seen to return about 18 months,
     * and zeros for the days before, which must not drop what was stored while it
     * still had them.
     */
    private const string HISTORY = '-17 months';

    /**
     * @param  SyncedListings  $listings  Which listings the site syncs.
     * @param  PerformanceGateway  $performance  Reads the metrics.
     * @param  MetricStore  $store  Where the figures are kept.
     */
    public function __construct(
        private SyncedListings $listings,
        private PerformanceGateway $performance,
        private MetricStore $store,
    ) {}

    /**
     * Mark every synced listing to be read, keeping the day each was read to.
     *
     * A listing the site no longer syncs is forgotten, unless its account group
     * could not be listed. Its stored figures stay until the retention limit.
     *
     * @param  bool  $backfill  Ask again for every day Google still returns.
     *
     * @throws RateLimitedException When Google still asks to slow down after the retries.
     * @throws UnavailableException When Google cannot be reached or refuses the sign-in.
     */
    // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
    // tests that omit the argument carry a listing on from where it was read to.
    // @pest-mutate-ignore: FalseToTrue
    public function plan(bool $backfill = false): MetricPlan
    {
        $synced = $this->listings->all();
        $names = array_keys($synced['listings']);

        MetricSyncRecord::query()->getConnection()->transaction(function () use ($synced, $names, $backfill): void {
            MetricSyncRecord::query()
                ->whereNotIn('listing', $names)
                ->whereNotIn('account', array_keys($synced['refused']))
                ->delete();

            foreach ($synced['listings'] as $name => $listing) {
                MetricSyncRecord::query()->updateOrCreate(
                    ['listing' => $name],
                    ['account' => $listing['account'], 'status' => self::PENDING, 'reason' => null, 'location_entry_id' => $listing['location_entry_id'], 'provider_entry_id' => $listing['provider_entry_id']] + ($backfill ? ['read_through' => null] : []),
                );
            }
        });

        return new MetricPlan(count($names), $synced['unmatched'], $synced['refused']);
    }

    /**
     * Read and store up to a number of listings that are still to be read.
     *
     * @param  int  $listings  The most listings to read.
     * @param  DateTimeImmutable  $now  When they are fetched.
     * @return bool Whether any listing is still to be read.
     *
     * @throws RateLimitedException When Google still asks to slow down after the retries; the listing stays to be read.
     * @throws UnavailableException When Google cannot be reached or refuses the sign-in; the listing stays to be read.
     */
    public function read(int $listings, DateTimeImmutable $now): bool
    {
        while ($listings > 0) {
            $record = MetricSyncRecord::query()->where('status', self::PENDING)->orderBy('attempts')->orderBy('id')->first();

            if ($record === null) {
                return false;
            }

            $this->listing($record, $now);
            $listings--;
        }

        return MetricSyncRecord::query()->where('status', self::PENDING)->exists();
    }

    /**
     * Every listing, and where it stands.
     *
     * @return list<array{listing: string, status: string, readThrough: string, reason: string}>
     */
    public function results(): array
    {
        $results = [];

        foreach (MetricSyncRecord::query()->orderBy('id')->get() as $record) {
            $row = $record->getAttributes();
            $results[] = [
                'listing' => Values::str($row['listing'] ?? null),
                'status' => Values::str($row['status'] ?? null),
                'readThrough' => Values::str($row['read_through'] ?? null),
                'reason' => Values::str($row['reason'] ?? null),
            ];
        }

        return $results;
    }

    /**
     * Read one listing's metrics and store them.
     */
    private function listing(MetricSyncRecord $record, DateTimeImmutable $now): void
    {
        $row = $record->getAttributes();
        $listing = Values::str($row['listing'] ?? null);
        $reached = Values::str($row['read_through'] ?? null);
        $utc = new DateTimeZone('UTC');

        // Today is not over, so the last day asked for is yesterday
        $to = new DateTimeImmutable($now->setTimezone($utc)->format('Y-m-d'), $utc)->modify('-1 day');
        $from = $reached === ''
            ? $to->modify(self::BACKFILL)
            : min(new DateTimeImmutable($reached, $utc), $to)->modify(self::REREAD);

        try {
            $series = $this->performance->multiDaily($listing, self::METRICS, $from, $to);
        } catch (UnavailableException $unavailableException) {
            throw $unavailableException;
        } catch (RateLimitedException $rateLimitedException) {
            // A used-up quota is not the listing's doing, so it is not counted against it
            if (! $rateLimitedException->daily) {
                // PHP adds a numeric string and an integer the same way
                // @pest-mutate-ignore: RemoveIntegerCast
                $attempts = (int) Values::str($row['attempts'] ?? null) + 1;
                $record->forceFill(['attempts' => $attempts]);

                // One listing Google keeps failing on must not be asked for without end
                if ($attempts >= self::MOST_REFUSALS) {
                    $record->forceFill(['status' => self::FAILED, 'reason' => $rateLimitedException->getMessage()])->save();

                    return;
                }

                $record->save();
            }

            throw $rateLimitedException;
        } catch (ApiException $apiException) {
            $record->forceFill(['status' => self::FAILED, 'reason' => $apiException->getMessage()])->save();

            return;
        }

        $missing = $this->store($listing, $series, $from, $to, $now);

        // Only where the listing still starts where this read did: a backfill asked
        // for while it ran stays to be read
        MetricSyncRecord::query()
            ->whereKey($record->getKey())
            ->where('read_through', $row['read_through'] ?? null)
            ->update(['attempts' => 0] + ($missing === []
                ? ['status' => self::DONE, 'read_through' => $to->format('Y-m-d')]
                : ['status' => self::INCOMPLETE, 'reason' => 'Google left out days of '.implode(', ', $missing)]));
    }

    /**
     * Store what Google returned for a range of days.
     *
     * A figure is saved where it is new or revised, and a stored one Google now
     * reports as zero is dropped. A day or a metric Google leaves out changes nothing.
     *
     * @param  array<string, array<string, int>>  $series  Metric => day => value.
     * @return list<string> The metrics that came back without every day asked for.
     */
    private function store(string $listing, array $series, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $now): array
    {
        $first = $from->format('Y-m-d');
        $last = $to->format('Y-m-d');
        $trusted = $to->modify(self::HISTORY)->format('Y-m-d');
        $days = [];

        for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
            $days[] = $day->format('Y-m-d');
        }

        $missing = [];
        $answered = [];

        foreach (self::METRICS as $metric) {
            $values = $series[$metric] ?? [];
            $stored = [];

            foreach ($this->store->between($listing, $metric, $first, $last) as $row) {
                $stored[$row->date] = $row->value;
            }

            foreach ($values as $date => $value) {
                if ($value !== 0) {
                    if (($stored[$date] ?? null) !== $value) {
                        $this->store->save(new DailyMetric($listing, $metric, $date, $value), $now);
                    }
                } elseif (isset($stored[$date]) && $date >= $trusted) {
                    $this->store->zero($listing, $metric, $date);
                }
            }

            $answered[] = array_keys($values);

            if (array_diff($days, array_keys($values)) !== []) {
                $missing[] = $metric;
            }
        }

        // A day is covered only where Google answered every metric for it
        $this->store->cover($listing, array_values(array_intersect($days, ...$answered)), $now);

        return $missing;
    }
}
