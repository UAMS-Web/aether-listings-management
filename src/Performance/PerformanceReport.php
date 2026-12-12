<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Performance;

use DateTimeImmutable;
use DateTimeZone;
use Statamic\Contracts\Auth\User;
use UAMSWeb\Aether\People\ListingsManagement\Access\Access;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;

/**
 * @phpstan-type Point array{date: string, value: ?int}
 * @phpstan-type Measure array{key: string, label: string, description: string, series: list<Point>, previous: list<Point>, total: int, previousTotal: ?int}
 * @phpstan-type Rollup list<array{id: string, label: string, listings: int, totals: array<string, int>}>
 * @phpstan-type Choices list<array{value: string, label: string}>
 * @phpstan-type Report array{from: string, to: string, previousFrom: ?string, previousTo: ?string, finalThrough: string, provisionalDays: list<string>, listings: int, unread: int, measures: list<Measure>, clinics: Rollup, serviceLines: Rollup, locations: Rollup, options: array{clinics: Choices, providers: Choices, serviceLines: Choices}}
 *
 * The statistics the dashboard and the export show: each listing's figures summed over a range,
 * for the listings a user may see and the filters they chose.
 */
final readonly class PerformanceReport
{
    /** The group of listings that name no service line. */
    public const string NO_LINE = '__none';

    /** The days Google's figures can still change after, so a day newer than this is not final. */
    public const int LAG_DAYS = 7;

    /** The charted measures, each the sum of one or more of Google's metrics. */
    public const array MEASURES = [
        'impressions' => [
            'label' => 'Listing impressions',
            'description' => 'Times a listing appeared in Google Search or Maps results. A person who sees two listings counts twice.',
            'metrics' => ['BUSINESS_IMPRESSIONS_DESKTOP_MAPS', 'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH', 'BUSINESS_IMPRESSIONS_MOBILE_MAPS', 'BUSINESS_IMPRESSIONS_MOBILE_SEARCH'],
        ],
        'website' => [
            'label' => 'Website clicks',
            'description' => 'Times someone chose the website link on a listing.',
            'metrics' => ['WEBSITE_CLICKS'],
        ],
        'calls' => [
            'label' => 'Calls',
            'description' => 'Times someone chose the call button on a listing.',
            'metrics' => ['CALL_CLICKS'],
        ],
        'directions' => [
            'label' => 'Direction requests',
            'description' => 'Times someone asked for directions to a listing.',
            'metrics' => ['BUSINESS_DIRECTION_REQUESTS'],
        ],
        'bookings' => [
            'label' => 'Bookings',
            'description' => 'Appointments booked from a listing.',
            'metrics' => ['BUSINESS_BOOKINGS'],
        ],
    ];

    /**
     * @param  ListingDirectory  $directory  The synced listings and what each belongs to.
     * @param  MetricStore  $store  Where the figures are kept.
     * @param  Access  $access  Says which listings a user may see.
     */
    public function __construct(
        private ListingDirectory $directory,
        private MetricStore $store,
        private Access $access,
    ) {}

    /**
     * Build the report.
     *
     * @param  User  $user  Who is asking; only their listings are counted.
     * @param  PerformanceQuery  $query  The range and filters.
     * @param  DateTimeImmutable  $today  The current time.
     * @return Report
     */
    public function build(User $user, PerformanceQuery $query, DateTimeImmutable $today): array
    {
        $visible = self::where($this->directory->listings(), fn (ListingInfo $listing): bool => $this->access->covers($user, $listing->locationEntryId, $listing->providerEntryId));
        $chosen = self::where($visible, $query->keeps(...));

        $finalThrough = self::finalThrough($chosen, $today);
        $days = self::days($query->from, $query->to);
        $previousDays = $query->compare ? self::days($query->previousFrom(), $query->previousTo()) : [];
        $figures = $this->store->range(array_map(static fn (ListingInfo $listing): string => $listing->listing, $chosen), $previousDays === [] ? $query->from : $previousDays[0], $query->to);

        $perListing = [];

        foreach ($chosen as $listing) {
            foreach (self::MEASURES as $key => $measure) {
                foreach ($measure['metrics'] as $metric) {
                    foreach ($figures[$listing->listing][$metric] ?? [] as $day => $value) {
                        $perListing[$listing->listing][$key][$day] = ($perListing[$listing->listing][$key][$day] ?? 0) + $value;
                    }
                }
            }
        }

        return [
            'from' => $query->from,
            'to' => $query->to,
            'previousFrom' => $query->compare ? $query->previousFrom() : null,
            'previousTo' => $query->compare ? $query->previousTo() : null,
            'finalThrough' => $finalThrough,
            'provisionalDays' => self::where($days, static fn (string $day): bool => $day > $finalThrough),
            'listings' => count($chosen),
            'unread' => count(self::where($chosen, static fn (ListingInfo $listing): bool => $listing->readThrough === null)),
            'measures' => $this->measures($chosen, $perListing, $days, $previousDays, $finalThrough),
            'clinics' => $this->rollup($chosen, $perListing, $days, $finalThrough, static fn (ListingInfo $listing): array => [$listing->locationEntryId ?? '' => $listing->clinic]),
            'serviceLines' => $this->rollup($chosen, $perListing, $days, $finalThrough, static fn (ListingInfo $listing): array => $listing->serviceLines === []
                ? [self::NO_LINE => 'No service line']
                : array_combine($listing->serviceLines, $listing->serviceLines)),
            'locations' => $this->rollup($chosen, $perListing, $days, $finalThrough, static fn (ListingInfo $listing): array => [$listing->listing => $listing->label()]),
            'options' => self::options($visible),
        ];
    }

    /**
     * The daily rows of an export: day, listing, its provider and service lines, the measure and its value.
     *
     * Days Google has not finalized are left out, so an export never holds a figure that can still change.
     *
     * @param  User  $user  Who is asking.
     * @param  PerformanceQuery  $query  The range and filters.
     * @param  DateTimeImmutable  $today  The current time.
     * @return iterable<int, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: int}> Rows of day, clinic, provider, listing type, service lines, measure and value.
     */
    public function rows(User $user, PerformanceQuery $query, DateTimeImmutable $today): iterable
    {
        $chosen = self::where($this->directory->listings(), fn (ListingInfo $listing): bool => $this->access->covers($user, $listing->locationEntryId, $listing->providerEntryId) && $query->keeps($listing));
        $finalThrough = self::finalThrough($chosen, $today);

        foreach (array_chunk($chosen, 200) as $chunk) {
            $figures = $this->store->range(array_map(static fn (ListingInfo $listing): string => $listing->listing, $chunk), $query->from, $query->to);

            foreach ($chunk as $listing) {
                foreach (self::MEASURES as $measure) {
                    $values = [];

                    foreach ($measure['metrics'] as $metric) {
                        foreach ($figures[$listing->listing][$metric] ?? [] as $day => $value) {
                            $values[$day] = ($values[$day] ?? 0) + $value;
                        }
                    }

                    ksort($values);

                    foreach ($values as $day => $value) {
                        if ($day <= $finalThrough) {
                            yield [$day, $listing->clinic, $listing->provider ?? '', $listing->isProvider() ? 'provider' : 'location', implode('; ', $listing->serviceLines), $measure['label'], $value];
                        }
                    }
                }
            }
        }
    }

    /**
     * The days from one to another, both included.
     *
     * @return list<string>
     */
    public static function days(string $from, string $to): array
    {
        $utc = new DateTimeZone('UTC');
        $days = [];

        for ($day = new DateTimeImmutable($from, $utc); $day->format('Y-m-d') <= $to; $day = $day->modify('+1 day')) {
            $days[] = $day->format('Y-m-d');
        }

        return $days;
    }

    /**
     * The last day whose figures are final: the lag behind today, and no later than any listing has been read to.
     *
     * @param  list<ListingInfo>  $listings  The listings counted.
     */
    private static function finalThrough(array $listings, DateTimeImmutable $today): string
    {
        $final = $today->setTimezone(new DateTimeZone('UTC'))->modify('-'.self::LAG_DAYS.' days')->format('Y-m-d');

        foreach ($listings as $listing) {
            if ($listing->readThrough !== null) {
                $final = min($final, $listing->readThrough);
            }
        }

        return $final;
    }

    /**
     * Each measure's daily series for the range and for the period before it, and its totals.
     *
     * @param  list<ListingInfo>  $listings
     * @param  array<string, array<string, array<string, int>>>  $perListing  Listing => measure => day => value.
     * @param  list<string>  $days
     * @param  list<string>  $previousDays
     * @return list<Measure>
     */
    private function measures(array $listings, array $perListing, array $days, array $previousDays, string $finalThrough): array
    {
        $measures = [];

        foreach (self::MEASURES as $key => $measure) {
            $daily = array_fill_keys([...$previousDays, ...$days], 0);

            foreach ($listings as $listing) {
                foreach ($perListing[$listing->listing][$key] ?? [] as $day => $value) {
                    $daily[$day] += $value;
                }
            }

            $series = static fn (array $range): array => array_map(static fn (string $day): array => ['date' => $day, 'value' => $day > $finalThrough ? null : $daily[$day]], $range);
            $total = static fn (array $range): int => array_sum(array_map(static fn (string $day): int => $day > $finalThrough ? 0 : $daily[$day], $range));

            $measures[] = [
                'key' => $key,
                'label' => $measure['label'],
                'description' => $measure['description'],
                'series' => $series($days),
                'previous' => $series($previousDays),
                'total' => $total($days),
                'previousTotal' => $previousDays === [] ? null : $total($previousDays),
            ];
        }

        return $measures;
    }

    /**
     * Totals by group, each listing counted once in every group it belongs to.
     *
     * @param  list<ListingInfo>  $listings
     * @param  array<string, array<string, array<string, int>>>  $perListing
     * @param  list<string>  $days
     * @param  callable(ListingInfo): array<string, string>  $groups  Group id => name, per listing.
     * @return Rollup
     */
    private function rollup(array $listings, array $perListing, array $days, string $finalThrough, callable $groups): array
    {
        $rows = [];

        foreach ($listings as $listing) {
            foreach ($groups($listing) as $id => $label) {
                $id = (string) $id;
                $rows[$id] ??= ['id' => $id, 'label' => $label, 'listings' => 0, 'totals' => array_fill_keys(array_keys(self::MEASURES), 0)];
                $rows[$id]['listings']++;

                foreach (array_keys(self::MEASURES) as $key) {
                    foreach ($days as $day) {
                        if ($day <= $finalThrough) {
                            $rows[$id]['totals'][$key] += $perListing[$listing->listing][$key][$day] ?? 0;
                        }
                    }
                }
            }
        }

        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $rows;
    }

    /**
     * The items a test keeps, in order and numbered from zero.
     *
     * @template T
     *
     * @param  list<T>  $items
     * @param  callable(T): bool  $keep
     * @return list<T>
     */
    private static function where(array $items, callable $keep): array
    {
        $kept = [];

        foreach ($items as $item) {
            if ($keep($item)) {
                $kept[] = $item;
            }
        }

        return $kept;
    }

    /**
     * What each filter offers: only entries the user may see.
     *
     * @param  list<ListingInfo>  $visible
     * @return array{clinics: Choices, providers: Choices, serviceLines: Choices}
     */
    private static function options(array $visible): array
    {
        $clinics = [];
        $providers = [];
        $lines = [];

        foreach ($visible as $listing) {
            if ($listing->locationEntryId !== null) {
                $clinics[$listing->locationEntryId] = $listing->clinic;
            }

            if ($listing->providerEntryId !== null) {
                $providers[$listing->providerEntryId] = $listing->provider ?? $listing->providerEntryId;
            }

            foreach ($listing->serviceLines === [] ? [self::NO_LINE => 'No service line'] : array_combine($listing->serviceLines, $listing->serviceLines) as $id => $label) {
                $lines[(string) $id] = $label;
            }
        }

        $shape = static function (array $options): array {
            asort($options, SORT_NATURAL | SORT_FLAG_CASE);

            return array_map(static fn (string|int $value, string $label): array => ['value' => (string) $value, 'label' => $label], array_keys($options), $options);
        };

        return ['clinics' => $shape($clinics), 'providers' => $shape($providers), 'serviceLines' => $shape($lines)];
    }
}
