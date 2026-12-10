<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

use DateTimeInterface;

// Google spells one URL segment as a single word
// cspell:ignore searchkeywords

/**
 * A listing's daily metrics and monthly search terms, through the Business
 * Profile Performance API. It stores nothing.
 *
 * Metric names are Google's `DailyMetric` values, such as `WEBSITE_CLICKS`. Google
 * leaves a day's value out when it is zero, so a day without one reads as zero.
 */
final readonly class PerformanceGateway
{
    /** The Business Profile Performance API. */
    private const string URL = 'https://businessprofileperformance.googleapis.com/v1';

    /** The most search terms Google returns in one page. */
    public const int MAX_PAGE_SIZE = 100;

    /**
     * @param  Client  $client  Signs and sends each request.
     * @param  ReadBudget  $budget  The pace of this API's reads.
     */
    public function __construct(private Client $client, private ReadBudget $budget = new ReadBudget) {}

    /**
     * One metric of a listing for each day of a range, both ends included.
     *
     * @param  string  $listing  The listing, `locations/456`.
     * @return array<string, int> `YYYY-MM-DD` => value.
     */
    public function daily(string $listing, string $metric, DateTimeInterface $from, DateTimeInterface $to): array
    {
        $query = ['dailyMetric' => $metric] + $this->days($from, $to);
        $data = $this->budget->read(fn (): array => $this->client->request('GET', self::URL.'/'.$listing.':getDailyMetricsTimeSeries', $query));

        return $this->series(Values::arr($data['timeSeries'] ?? null));
    }

    /**
     * Several metrics of a listing for each day of a range, in one call.
     *
     * @param  string  $listing  The listing, `locations/456`.
     * @param  list<string>  $metrics  The metrics to read.
     * @return array<string, array<string, int>> Metric => `YYYY-MM-DD` => value, for the metrics Google returns.
     */
    public function multiDaily(string $listing, array $metrics, DateTimeInterface $from, DateTimeInterface $to): array
    {
        // Google takes the metric parameter repeated, which a query array cannot express
        $query = http_build_query($this->days($from, $to));

        foreach ($metrics as $metric) {
            $query .= '&dailyMetrics='.rawurlencode($metric);
        }

        $data = $this->budget->read(fn (): array => $this->client->request('GET', self::URL.'/'.$listing.':fetchMultiDailyMetricsTimeSeries?'.$query));
        $result = [];

        foreach (Values::arrays($data['multiDailyMetricTimeSeries'] ?? null) as $group) {
            foreach (Values::arrays($group['dailyMetricTimeSeries'] ?? null) as $entry) {
                $result[Values::str($entry['dailyMetric'] ?? null)] = $this->series(Values::arr($entry['timeSeries'] ?? null));
            }
        }

        return $result;
    }

    /**
     * One page of the search terms that showed a listing, over a range of months.
     *
     * @param  string  $listing  The listing, `locations/456`.
     * @param  string  $pageToken  The previous page's token; empty for the first.
     */
    public function searchKeywords(string $listing, DateTimeInterface $from, DateTimeInterface $to, string $pageToken = '', int $pageSize = self::MAX_PAGE_SIZE): SearchKeywordPage
    {
        $query = [
            'monthlyRange.startMonth.year' => (int) $from->format('Y'),
            'monthlyRange.startMonth.month' => (int) $from->format('n'),
            'monthlyRange.endMonth.year' => (int) $to->format('Y'),
            'monthlyRange.endMonth.month' => (int) $to->format('n'),
            'pageSize' => max(1, min(self::MAX_PAGE_SIZE, $pageSize)),
        ] + ($pageToken !== '' ? ['pageToken' => $pageToken] : []);

        $data = $this->budget->read(fn (): array => $this->client->request('GET', self::URL.'/'.$listing.'/searchkeywords/impressions/monthly', $query));
        $keywords = [];

        foreach (Values::arrays($data['searchKeywordsCounts'] ?? null) as $count) {
            $value = Values::arr($count['insightsValue'] ?? null);
            $keywords[] = new SearchKeyword(Values::str($count['searchKeyword'] ?? null), $this->number($value['value'] ?? null), $this->number($value['threshold'] ?? null));
        }

        return new SearchKeywordPage($keywords, Values::str($data['nextPageToken'] ?? null));
    }

    /**
     * The query parameters of a range of days.
     *
     * @return array<string, int>
     */
    private function days(DateTimeInterface $from, DateTimeInterface $to): array
    {
        $query = [];

        foreach (['startDate' => $from, 'endDate' => $to] as $end => $date) {
            $query['dailyRange.'.$end.'.year'] = (int) $date->format('Y');
            $query['dailyRange.'.$end.'.month'] = (int) $date->format('n');
            $query['dailyRange.'.$end.'.day'] = (int) $date->format('j');
        }

        return $query;
    }

    /**
     * A time series as values by day.
     *
     * @param  array<array-key, mixed>  $series  The `TimeSeries` object.
     * @return array<string, int>
     *
     * @throws ApiException When a point has no full date, or a value that is not a number.
     */
    private function series(array $series): array
    {
        $values = [];

        foreach (Values::arrays($series['datedValues'] ?? null) as $point) {
            $date = Values::arr($point['date'] ?? null);
            $year = $this->number($date['year'] ?? null);
            $month = $this->number($date['month'] ?? null);
            $day = $this->number($date['day'] ?? null);
            $value = array_key_exists('value', $point) ? $this->number($point['value']) : 0;

            // A point that cannot be read fails the call rather than being stored as a day or a count it is not
            if ($year === null || $month === null || $day === null || $value === null) {
                throw new ApiException('Google API GET failed: a daily metric point has no full date or no readable value');
            }

            $values[sprintf('%04d-%02d-%02d', $year, $month, $day)] = $value;
        }

        return $values;
    }

    /**
     * An integer Google sends as a number or as text, or null when it is neither.
     */
    private function number(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
