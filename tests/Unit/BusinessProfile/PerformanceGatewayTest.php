<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\PerformanceGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SearchKeyword;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SearchKeywordPage;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

/**
 * Daily metrics and search terms, on a fake transport.
 *
 * @command  vendor/bin/pest tests/Unit/BusinessProfile/PerformanceGatewayTest.php
 */
function performanceOn(FakeTransport $transport): PerformanceGateway
{
    $gateways = new Gateways;

    return new PerformanceGateway($gateways->client($transport), $gateways->budget());
}

/**
 * A time series of two days, the second with its zero left out.
 *
 * @return array<string, mixed>
 */
function seriesResource(): array
{
    return ['datedValues' => [
        ['date' => ['year' => 2026, 'month' => 1, 'day' => 9], 'value' => '12'],
        ['date' => ['year' => 2026, 'month' => 1, 'day' => 10]],
    ]];
}

it('reads one metric by day, a day without a value being zero', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['timeSeries' => seriesResource()]));

    $values = performanceOn($transport)->daily('locations/2', 'WEBSITE_CLICKS', new DateTimeImmutable('2025-11-30'), new DateTimeImmutable('2026-01-10'));

    expect($values)->toBe(['2026-01-09' => 12, '2026-01-10' => 0])
        ->and($transport->apiRequests()[0]['url'])->toBe('https://businessprofileperformance.googleapis.com/v1/locations/2:getDailyMetricsTimeSeries?dailyMetric=WEBSITE_CLICKS'
            .'&dailyRange.startDate.year=2025&dailyRange.startDate.month=11&dailyRange.startDate.day=30'
            .'&dailyRange.endDate.year=2026&dailyRange.endDate.month=1&dailyRange.endDate.day=10');
});

it('reads several metrics in one call, repeating the metric parameter', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['multiDailyMetricTimeSeries' => [['dailyMetricTimeSeries' => [
        ['dailyMetric' => 'CALL_CLICKS', 'timeSeries' => seriesResource()],
        ['dailyMetric' => 'WEBSITE_CLICKS'],
    ]]]]));

    $values = performanceOn($transport)->multiDaily('locations/2', ['CALL_CLICKS', 'WEBSITE_CLICKS'], new DateTimeImmutable('2026-01-09'), new DateTimeImmutable('2026-01-10'));

    expect($values)->toBe(['CALL_CLICKS' => ['2026-01-09' => 12, '2026-01-10' => 0], 'WEBSITE_CLICKS' => []])
        ->and($transport->apiRequests()[0]['url'])->toBe('https://businessprofileperformance.googleapis.com/v1/locations/2:fetchMultiDailyMetricsTimeSeries?'
            .'dailyRange.startDate.year=2026&dailyRange.startDate.month=1&dailyRange.startDate.day=9'
            .'&dailyRange.endDate.year=2026&dailyRange.endDate.month=1&dailyRange.endDate.day=10'
            .'&dailyMetrics=CALL_CLICKS&dailyMetrics=WEBSITE_CLICKS');
});

it('reads a page of search terms, a count or a threshold each', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['searchKeywordsCounts' => [
        ['searchKeyword' => 'clinic', 'insightsValue' => ['value' => '40']],
        ['searchKeyword' => 'doctor', 'insightsValue' => ['threshold' => '15']],
    ], 'nextPageToken' => 'next']));

    $page = performanceOn($transport)->searchKeywords('locations/2', new DateTimeImmutable('2025-12-01'), new DateTimeImmutable('2026-02-28'));

    expect($page->keywords)->toEqual([new SearchKeyword('clinic', 40, null), new SearchKeyword('doctor', null, 15)])
        ->and($page->nextPageToken)->toBe('next')
        ->and($transport->apiRequests()[0]['url'])->toBe('https://businessprofileperformance.googleapis.com/v1/locations/2/searchkeywords/impressions/monthly?'
            .'monthlyRange.startMonth.year=2025&monthlyRange.startMonth.month=12&monthlyRange.endMonth.year=2026&monthlyRange.endMonth.month=2&pageSize=100');
});

it('asks for the next page of terms by its token, within the page sizes Google takes', function (int $asked, int $sent): void {
    $transport = new FakeTransport;
    $month = new DateTimeImmutable('2026-01-01');

    $page = performanceOn($transport)->searchKeywords('locations/2', $month, $month, 'next', $asked);

    expect($transport->apiRequests()[0]['url'])->toEndWith('&pageSize='.$sent.'&pageToken=next')
        ->and([$page->keywords, $page->nextPageToken])->toBe([[], '']);
})->with([[0, 1], [1, 1], [100, 100], [101, 100]]);

it('names a refusal, and retries a refused read on each call', function (Closure $call): void {
    $day = new DateTimeImmutable('2026-01-01');
    $denied = Gateways::answering(FakeTransport::json(['error' => ['message' => 'API has not been used']], 403));
    $slow = Gateways::answering(FakeTransport::json([], 429));

    expect(fn () => $call(performanceOn($denied), $day))->toThrow(ApiException::class, 'API has not been used')
        ->and(fn () => $call(performanceOn($slow), $day))->toThrow(ApiException::class)
        ->and($slow->apiRequests())->toHaveCount(4);
})->with([
    'daily' => [fn (PerformanceGateway $gateway, DateTimeImmutable $day): array => $gateway->daily('locations/2', 'CALL_CLICKS', $day, $day)],
    'multiDaily' => [fn (PerformanceGateway $gateway, DateTimeImmutable $day): array => $gateway->multiDaily('locations/2', ['CALL_CLICKS'], $day, $day)],
    'searchKeywords' => [fn (PerformanceGateway $gateway, DateTimeImmutable $day): SearchKeywordPage => $gateway->searchKeywords('locations/2', $day, $day)],
]);

it('fails the call on a point it cannot read', function (array $point): void {
    $transport = Gateways::answering(FakeTransport::json(['timeSeries' => ['datedValues' => [$point]]]));
    $day = new DateTimeImmutable('2026-01-01');

    expect(fn (): array => performanceOn($transport)->daily('locations/2', 'CALL_CLICKS', $day, $day))->toThrow(ApiException::class, 'a daily metric point has no full date or no readable value');
})->with([
    'no date' => [['value' => '4']],
    'no year' => [['date' => ['month' => 1, 'day' => 1], 'value' => '4']],
    'no month' => [['date' => ['year' => 2026, 'day' => 1], 'value' => '4']],
    'no day' => [['date' => ['year' => 2026, 'month' => 1], 'value' => '4']],
    'a value that is no number' => [['date' => ['year' => 2026, 'month' => 1, 'day' => 1], 'value' => 'many']],
]);
