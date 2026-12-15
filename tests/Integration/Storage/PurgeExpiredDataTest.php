<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Statamic\Contracts\Addons\SettingsRepository;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DailyMetric;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeSettingsRepository;

/**
 * The scheduled purge, over the database stores and the saved settings.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/PurgeExpiredDataTest.php
 */
beforeEach(function (): void {
    Artisan::call('migrate');

    $written = new DateTimeImmutable('2025-01-01 00:00:00 UTC');
    $fetched = new DateTimeImmutable('2026-01-01 00:00:00 UTC');
    app(ReviewStore::class)->save(new StoredReview('locations/1', 'r1', 5, $written, $written), $fetched);
    app(MetricStore::class)->save(new DailyMetric('locations/1', 'CALL_CLICKS', '2025-01-01', 3), $fetched);
});

it('creates every table when both switches are on', function (): void {
    expect(Schema::hasTable('listings_review_versions'))->toBeTrue()
        ->and(Schema::hasTable('listings_review_states'))->toBeTrue()
        ->and(Schema::hasTable('listings_daily_metrics'))->toBeTrue()
        ->and(Schema::hasTable('listings_purged_copies'))->toBeTrue();
});

it('deletes data stored longer than the default 30 days', function (): void {
    $this->travelTo('2026-02-01 00:00:00 UTC');

    expect(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(Artisan::output())->toContain('Review versions purged: 1')->toContain('Daily metrics purged: 1');

    expect(app(ReviewStore::class)->find('locations/1', 'r1'))->toBeNull();
});

it('keeps data inside the limit', function (): void {
    $this->travelTo('2026-01-20 00:00:00 UTC');

    expect(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(Artisan::output())->toContain('Review versions purged: 0')->toContain('Daily metrics purged: 0');
});

it('deletes nothing with the limit off', function (): void {
    app()->instance(SettingsRepository::class, new FakeSettingsRepository(['limit_retention' => false]));
    $this->travelTo('2030-01-01 00:00:00 UTC');

    expect(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(Artisan::output())->toContain('Retention of Google data is not limited; none of it was purged.')->not->toContain('Review versions purged: 0');

    expect(app(ReviewStore::class)->find('locations/1', 'r1'))->not->toBeNull();
});

it('runs hourly without overlapping itself', function (): void {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => str_contains((string) $event->command, 'listings-management:purge')));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 * * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->expiresAt)->toBe(55);
});

it('purges the other store when one fails, and reports the failure', function (): void {
    Exceptions::fake();
    Schema::drop('listings_review_versions');

    expect(Artisan::call('listings-management:purge'))->toBe(1)
        ->and(Artisan::output())->toContain('Review versions could not be purged')->toContain('Daily metrics purged: 1');

    // The host's log hears of it too, not only the command's output
    Exceptions::assertReported(QueryException::class);
});

/** A history row written at this moment. */
function historyRow(string $at, string $comment): void
{
    test()->travelTo($at);
    app(ReplyHistory::class)->record('locations/1', 'r1', $comment, null, 'draft', 'writer');
}

/**
 * @return list<?string>
 */
function historyKept(): array
{
    return array_column(app(ReplyHistory::class)->of('locations/1', 'r1'), 'comment');
}

it('keeps the reply history for good until a number of days is set', function (mixed $days): void {
    app()->instance(SettingsRepository::class, new FakeSettingsRepository(['reply_history_days' => $days]));
    historyRow('2020-01-01 00:00:00 UTC', 'old');
    $this->travelTo('2030-01-01 00:00:00 UTC');

    // The review expires, and its history gains the step that says so
    expect(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(Artisan::output())->not->toContain('Reply history')
        ->and(historyKept())->toBe(['old', null])
        ->and(array_column(app(ReplyHistory::class)->of('locations/1', 'r1'), 'to'))->toBe(['draft', ReplyHistory::EXPIRED]);
})->with([null, '', 0, -1, 'soon', 1.5]);

it('purges history older than the days set, and nothing newer', function (mixed $days): void {
    app()->instance(SettingsRepository::class, new FakeSettingsRepository(['reply_history_days' => $days, 'limit_retention' => false]));
    historyRow('2026-01-01 00:00:00 UTC', 'old');
    historyRow('2026-01-01 00:00:01 UTC', 'new');
    $this->travelTo('2026-01-11 00:00:00 UTC');

    expect(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(Artisan::output())->toContain('Reply history purged: 1')->toContain('Retention of Google data is not limited')
        ->and(historyKept())->toBe(['new']);
})->with([10, '10']);

it('keeps the history for as little as a day', function (): void {
    app()->instance(SettingsRepository::class, new FakeSettingsRepository(['reply_history_days' => 1]));
    historyRow('2026-01-01 00:00:00 UTC', 'old');
    $this->travelTo('2026-01-03 00:00:00 UTC');

    expect(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(historyKept())->toBe([]);
});

it('reports a history it cannot purge, and still purges the rest', function (): void {
    Exceptions::fake();
    app()->instance(SettingsRepository::class, new FakeSettingsRepository(['reply_history_days' => 10]));
    historyRow('2026-01-01 00:00:00 UTC', 'old');
    // The database refuses the delete
    DB::statement("create trigger keep_history before delete on listings_reply_history begin select raise(abort, 'kept'); end");
    $this->travelTo('2026-02-01 00:00:00 UTC');

    expect(Artisan::call('listings-management:purge'))->toBe(1)
        ->and(Artisan::output())->toContain('Reply history could not be purged')->toContain('Review versions purged: 1');
    Exceptions::assertReported(QueryException::class);
});

it('leaves a site without the history table to purge the rest', function (): void {
    app()->instance(SettingsRepository::class, new FakeSettingsRepository(['reply_history_days' => 10]));
    Schema::drop('listings_reply_history');
    $this->travelTo('2026-02-01 00:00:00 UTC');

    expect(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(Artisan::output())->toContain('Reply history purged: 0')->toContain('Review versions purged: 1');
});
