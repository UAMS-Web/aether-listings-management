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
 * @phpstan-type Period array{from: string, to: string, settledDays: int, listings: int, listingsCovered: int, gapDays: list<string>, complete: bool}
 * @phpstan-type Coverage array{current: Period, previous: ?Period, comparable: bool, summary: list<string>}
 * @phpstan-type Report array{coverage: Coverage, from: string, to: string, previousFrom: ?string, previousTo: ?string, finalThrough: string, provisionalDays: list<string>, listings: int, unread: int, combined: bool, measureColumns: list<array{key: string, label: string}>, measures: list<Measure>, owners: Rollup, clinics: Rollup, serviceLines: Rollup, locations: Rollup, options: array{owners: Choices, clinics: Choices, providers: Choices, serviceLines: Choices}}
 *
 * The statistics the dashboard and the export show: each listing's figures summed over a range,
 * for the listings a user may see and the filters they chose.
 *
 * A total combines listings of one owner only. Where the listings chosen belong to more than one owner there is no
 * total over all of them: `combined` is false, `measures` is empty, `owners` holds one total per owner, and every
 * other rollup is split by owner, so a row never counts the listings of two owners.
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

        $coverage = $this->coverage($chosen, $days, $previousDays, $finalThrough);
        $combined = count(array_unique(array_map(static fn (ListingInfo $listing): string => $listing->owner, $chosen))) <= 1;

        return [
            'coverage' => $coverage,
            'from' => $query->from,
            'to' => $query->to,
            'previousFrom' => $query->compare ? $query->previousFrom() : null,
            'previousTo' => $query->compare ? $query->previousTo() : null,
            'finalThrough' => $finalThrough,
            'provisionalDays' => self::where($days, static fn (string $day): bool => $day > $finalThrough),
            'listings' => count($chosen),
            'unread' => count(self::where($chosen, static fn (ListingInfo $listing): bool => $listing->readThrough === null)),
            'combined' => $combined,
            'measureColumns' => array_map(static fn (string $key, array $measure): array => ['key' => $key, 'label' => $measure['label']], array_keys(self::MEASURES), self::MEASURES),
            // With more than one owner there is no total over them all, so no chart is drawn
            'measures' => $combined ? $this->measures($chosen, $perListing, $days, $previousDays, $finalThrough) : [],
            'owners' => $this->rollup($chosen, $perListing, $days, $finalThrough, static fn (ListingInfo $listing): array => [$listing->owner => $listing->ownerLabel === '' ? 'Listings' : $listing->ownerLabel], false),
            'clinics' => $this->rollup($chosen, $perListing, $days, $finalThrough, static fn (ListingInfo $listing): array => [$listing->locationEntryId ?? '' => $listing->clinic], ! $combined),
            'serviceLines' => $this->rollup($chosen, $perListing, $days, $finalThrough, static fn (ListingInfo $listing): array => $listing->serviceLines === []
                ? [self::NO_LINE => 'No service line']
                : array_combine($listing->serviceLines, $listing->serviceLines), ! $combined),
            'locations' => $this->rollup($chosen, $perListing, $days, $finalThrough, static fn (ListingInfo $listing): array => [$listing->listing => $listing->label()], ! $combined),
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
     * @return iterable<int, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: int, 7: string}> Rows of day, clinic, provider, listing type, service lines, measure, value and owner.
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
                            yield [$day, $listing->clinic, $listing->provider ?? '', $listing->isProvider() ? 'provider' : 'location', implode('; ', $listing->serviceLines), $measure['label'], $value, $listing->ownerLabel];
                        }
                    }
                }
            }
        }
    }

    /**
     * Sentences saying which listings and days the figures cover, for an export to carry.
     *
     * @param  User  $user  Who is asking; only their listings are counted.
     * @param  PerformanceQuery  $query  The range and filters.
     * @param  DateTimeImmutable  $today  The current time.
     * @return list<string>
     */
    public function coverageNotes(User $user, PerformanceQuery $query, DateTimeImmutable $today): array
    {
        $chosen = self::where($this->directory->listings(), fn (ListingInfo $listing): bool => $this->access->covers($user, $listing->locationEntryId, $listing->providerEntryId) && $query->keeps($listing));
        $previousDays = $query->compare ? self::days($query->previousFrom(), $query->previousTo()) : [];
        $notes = $this->coverage($chosen, self::days($query->from, $query->to), $previousDays, self::finalThrough($chosen, $today))['summary'];

        return [...$notes, 'Days after '.self::finalThrough($chosen, $today).' are not final, so this file leaves them out.'];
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
     * Which of the listings chosen have a figure, or a known zero, for each settled day of the range and of the one before it.
     *
     * A day with no figure counts as zero only where Google answered it for the listing, so a listing never read, one
     * whose read failed and one whose days expired leave a gap instead of a zero.
     *
     * @param  list<ListingInfo>  $listings
     * @param  list<string>  $days
     * @param  list<string>  $previousDays
     * @return Coverage
     */
    private function coverage(array $listings, array $days, array $previousDays, string $finalThrough): array
    {
        $names = array_map(static fn (ListingInfo $listing): string => $listing->listing, $listings);
        $first = $previousDays === [] ? $days[0] : $previousDays[0];
        $covered = $this->store->covered($names, $first, $days[count($days) - 1]);

        $period = static function (array $range) use ($names, $covered, $finalThrough): array {
            $settled = self::where($range, static fn (string $day): bool => $day <= $finalThrough);
            $gaps = [];
            $full = 0;

            foreach ($names as $name) {
                $missing = self::where($settled, static fn (string $day): bool => ! isset($covered[$name][$day]));
                $full += $missing === [] ? 1 : 0;

                foreach ($missing as $day) {
                    $gaps[$day] = $day;
                }
            }

            ksort($gaps);

            return [
                'from' => $range[0],
                'to' => $range[count($range) - 1],
                'settledDays' => count($settled),
                'listings' => count($names),
                'listingsCovered' => $full,
                'gapDays' => array_values($gaps),
                'complete' => $full === count($names),
            ];
        };

        $current = $period($days);
        $previous = $previousDays === [] ? null : $period($previousDays);
        $comparable = $current['complete'] && ($previous === null || $previous['complete']);

        $summary = [self::describe('This period', $current)];

        if ($previous !== null) {
            $summary[] = self::describe('The previous period', $previous);

            if (! $comparable) {
                $summary[] = 'The change from the previous period is not shown, because the two periods are not both covered in full.';
            }
        }

        return ['current' => $current, 'previous' => $previous, 'comparable' => $comparable, 'summary' => $summary];
    }

    /**
     * One sentence on how fully a period is covered.
     *
     * @param  Period  $period
     */
    private static function describe(string $name, array $period): string
    {
        $range = $period['from'].' to '.$period['to'];

        if ($period['complete']) {
            return $name.' ('.$range.'): every one of the '.$period['listings'].' listings has every settled day.';
        }

        $shown = array_slice($period['gapDays'], 0, 5);
        $more = count($period['gapDays']) - count($shown);

        return $name.' ('.$range.'): only '.$period['listingsCovered'].' of '.$period['listings'].' listings have every settled day. Figures are missing, not zero, for '.implode(', ', $shown).($more > 0 ? ' and '.$more.' more days' : '').'.';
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
     * Where the groups are split by owner, a group is one owner's listings in it, so no row adds the listings of two owners.
     *
     * @param  list<ListingInfo>  $listings
     * @param  array<string, array<string, array<string, int>>>  $perListing
     * @param  list<string>  $days
     * @param  callable(ListingInfo): array<string, string>  $groups  Group id => name, per listing.
     * @param  bool  $byOwner  Whether each group is split into one per owner.
     * @return Rollup
     */
    private function rollup(array $listings, array $perListing, array $days, string $finalThrough, callable $groups, bool $byOwner): array
    {
        $rows = [];

        foreach ($listings as $listing) {
            foreach ($groups($listing) as $id => $label) {
                $id = $byOwner ? $listing->owner.'|'.$id : (string) $id;
                $label = $byOwner && $listing->ownerLabel !== '' ? $label.' ('.$listing->ownerLabel.')' : $label;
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
     * @return array{owners: Choices, clinics: Choices, providers: Choices, serviceLines: Choices}
     */
    private static function options(array $visible): array
    {
        $owners = [];
        $clinics = [];
        $providers = [];
        $lines = [];

        foreach ($visible as $listing) {
            $owners[$listing->owner] = $listing->ownerLabel === '' ? 'Listings' : $listing->ownerLabel;

            if ($listing->locationEntryId !== null) {
                $clinics[$listing->locationEntryId] = $listing->clinic;
            }

            if ($listing->providerEntryId !== null) {
                $providers[$listing->providerEntryId] = $listing->provider ?? $listing->providerEntryId;
            }

            foreach ($listing->serviceLines === [] ? [self::NO_LINE => 'No service line'] : array_combine($listing->serviceLines, $listing->serviceLines) as $id => $label) {
                $lines[$id] = $label;
            }
        }

        $shape = static function (array $options): array {
            asort($options, SORT_NATURAL | SORT_FLAG_CASE);

            return array_map(static fn (string|int $value, string $label): array => ['value' => (string) $value, 'label' => $label], array_keys($options), $options);
        };

        return ['owners' => $shape($owners), 'clinics' => $shape($clinics), 'providers' => $shape($providers), 'serviceLines' => $shape($lines)];
    }
}
