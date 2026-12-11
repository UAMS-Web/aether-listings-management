<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\Performance\MetricSync;

/**
 * Google's Performance API as the run sees it: each listing answers for the days
 * asked, with a value for the days set here and zero for the others.
 */
final class FakePerformance
{
    /** @var list<string> */
    public array $listings = ['locations/1'];

    /** @var array<string, int> Listing, metric and day, joined by spaces => value. */
    public array $values = [];

    /** @var array<string, HttpResponse> Listing => what it answers instead. */
    public array $answers = [];

    /** @var list<string> Metrics left out of every reply. */
    public array $absentMetrics = [];

    /** @var list<string> Days left out of every reply. */
    public array $absentDays = [];

    /** @var list<array{listing: string, from: string, to: string}> */
    public array $asked = [];

    /** @var list<string> The metrics reads as sent. */
    public array $urls = [];

    public FakeTransport $transport;

    /** Run once while the next metrics reply is on its way. */
    public ?Closure $meanwhile = null;

    public function __construct()
    {
        $this->transport = new FakeTransport(function (string $method, string $url): ?HttpResponse {
            if (str_contains($url, 'oauth2')) {
                return null;
            }

            if (preg_match('#(locations/\d+):fetchMultiDailyMetricsTimeSeries#', $url, $match) !== 1) {
                return FakeTransport::json(['locations' => array_map(static fn (string $name): array => ['name' => $name], $this->listings)]);
            }

            $listing = $match[1];
            $this->urls[] = $url;
            $from = self::date($url, 'startDate');
            $to = self::date($url, 'endDate');
            $this->asked[] = ['listing' => $listing, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];

            if ($this->meanwhile instanceof Closure) {
                ($this->meanwhile)();
                $this->meanwhile = null;
            }

            if (isset($this->answers[$listing])) {
                return $this->answers[$listing];
            }

            $series = [];

            foreach (array_diff(MetricSync::METRICS, $this->absentMetrics) as $metric) {
                $points = [];

                for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
                    $key = $day->format('Y-m-d');

                    if (in_array($key, $this->absentDays, true)) {
                        continue;
                    }

                    $value = $this->values[$listing.' '.$metric.' '.$key] ?? 0;
                    $points[] = ['date' => ['year' => (int) $day->format('Y'), 'month' => (int) $day->format('n'), 'day' => (int) $day->format('j')]]
                        + ($value === 0 ? [] : ['value' => (string) $value]);
                }

                $series[] = ['dailyMetric' => $metric, 'timeSeries' => ['datedValues' => $points]];
            }

            return FakeTransport::json(['multiDailyMetricTimeSeries' => [['dailyMetricTimeSeries' => $series]]]);
        });
    }

    private static function date(string $url, string $end): DateTimeImmutable
    {
        $part = static fn (string $name): int => preg_match('/dailyRange\.'.$end.'\.'.$name.'=(\d+)/', $url, $match) === 1 ? (int) $match[1] : 0;

        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $part('year'), $part('month'), $part('day')), new DateTimeZone('UTC'));
    }
}
