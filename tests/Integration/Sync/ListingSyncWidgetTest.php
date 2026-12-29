<?php

declare(strict_types=1);

// cspell:ignore lrange zrange zrangebyscore withscores

use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisClusterConnection;
use Illuminate\Redis\Connections\PredisClusterConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Action;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuota;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Kind;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Outcome;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ProductionCheck;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SyncItem;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Dashboard\ListingSyncWidget;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\FileActivityLog;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\QueuedSyncJobs;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ActivityLog;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ModeStore;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncBackoff;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncListingEntry;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncOverview;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncStep;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * The dashboard widget's figures and who sees it.
 *
 * @command  vendor/bin/pest tests/Integration/Sync/ListingSyncWidgetTest.php
 */
covers(ListingSyncWidget::class, SyncOverview::class, QueuedSyncJobs::class, SyncBackoff::class, SyncListingEntry::class, ListingSyncRunner::class, CreateQuota::class, FileActivityLog::class);

beforeEach(function (): void {
    ListingContent::site();
    ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    config()->set('queue.default', 'database');
    config()->set('app.timezone', 'America/Chicago');
    // 2026-03-10 12:00 in Chicago
    Carbon::setTestNow(Carbon::parse('2026-03-10 17:00:00', 'UTC'));

    Schema::create('jobs', static function (Blueprint $table): void {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
});

/**
 * @return array{
 *     status: array{state: string, label: string, detail: string},
 *     productionFix: string,
 *     quota: array{today: int, budget: int, resets: string, days: list<array{day: string, created: int}>},
 *     queue: ?array<array-key, mixed>,
 *     outcomes: array<string, int>,
 *     unreadable: bool
 * }
 */
function widgetData(): array
{
    return app(SyncOverview::class)->data();
}

function widgetJob(int $in, string $name = SyncListingEntry::class, ?int $reserved = null, string $queue = 'default'): void
{
    DB::table('jobs')->insert([
        'queue' => $queue,
        'payload' => json_encode(['displayName' => $name]),
        'attempts' => 0,
        'reserved_at' => $reserved,
        'available_at' => now()->getTimestamp() + $in,
        'created_at' => now()->getTimestamp(),
    ]);
}

function widgetUser(string ...$permissions): void
{
    $role = Role::make();
    $user = User::make();

    if (! $role instanceof FileRole || ! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its roles and users in files.');
    }

    $role->handle('widget-viewer');
    $role->permissions(['access cp', ...$permissions]);
    Role::shouldReceive('find')->andReturn($role);
    $user->id('widget-viewer');
    $user->email('viewer@example.com');
    $user->assignRole('widget-viewer');

    test()->actingAs($user);
}

/** @return list<array<array-key, mixed>> */
function dashboardWidgets(): array
{
    config()->set('statamic.cp.widgets', [['type' => 'listing_sync']]);
    $page = Values::arr(test()->get(Values::str(cp_route('index')).'/dashboard', ['X-Inertia' => 'true'])->assertOk()->json());

    return array_values(array_map(Values::arr(...), Values::arr(Values::arr($page['props'] ?? null)['widgets'] ?? null)));
}

it('puts the widget on the dashboard for a user with the permission, asking Google nothing', function (): void {
    widgetUser('manage listing sync');
    $google = new FakeTransport;
    app()->instance(Transport::class, $google);

    $component = Values::arr(dashboardWidgets()[0]['component'] ?? null);
    $props = Values::arr($component['props'] ?? null);

    expect($component['name'] ?? null)->toBe('listings-management-sync-widget')
        ->and([$props['settingsUrl'], $props['logUrl']])->toBe([cp_route('listings-management.settings'), cp_route('listings-management.activity')])
        ->and(array_keys($props))->toBe(['status', 'productionFix', 'quota', 'queue', 'outcomes', 'unreadable', 'settingsUrl', 'logUrl'])
        ->and($google->requests)->toBe([]);
});

it('leaves the widget off the dashboard without the permission', function (): void {
    widgetUser();

    expect(dashboardWidgets())->toBe([])
        ->and(app(ListingSyncWidget::class)->component())->toBeNull();
});

it('has no widget for a visitor who is not signed in', function (): void {
    expect(app(ListingSyncWidget::class)->component())->toBeNull();
});

it('picks one status', function (Closure $set, string $state, string $label, string $detail = ''): void {
    config()->set('aether-listings-management.modes.uams', 'live');
    $set();

    expect(widgetData()['status'])->toBe(['state' => $state, 'label' => $label, 'detail' => $detail]);
})->with([
    'nothing to do' => [static fn (): null => null, 'idle', 'Idle'],
    'a job being run' => [static fn () => widgetJob(0, reserved: now()->getTimestamp()), 'running', 'Running'],
    'every silo off, with nothing queued' => [static fn () => app(ModeStore::class)->save(['uams' => 'off', 'partner' => 'off']), 'off', 'Off'],
    'no silo live' => [static fn () => app(ModeStore::class)->save(['uams' => 'dry-run']), 'dry-run', 'Dry run'],
    'a live silo off production' => [
        static fn () => config()->set('aether-listings-management.production_host', ''),
        'dry-run', 'Dry run', 'BUSINESS_PROFILE_PRODUCTION_HOST is not set',
    ],
    'a refused run' => [static fn () => app(SyncBackoff::class)->record(now()->getTimestamp() + 60), 'backed-off', 'Backed off until Mar 10, 12:01 PM CDT'],
    'a wait that ends now' => [static fn () => Cache::put('gbp-listings:backed-off-until', now()->getTimestamp()), 'idle', 'Idle'],
    'a queue that cannot be read' => [static fn () => Schema::drop('jobs'), 'idle', 'Idle'],
    'creates paused for the day' => [
        static fn () => app(CreateQuotaStore::class)->pauseUntil(CreateQuota::nextReset(now()->getTimestamp())),
        'paused', 'Creates paused until Mar 11, 2:00 AM CDT (resets at Pacific midnight)', '14 hours left',
    ],
]);

it('gives the line to set only where a silo set to live is held back', function (string $mode, bool $held): void {
    config()->set('aether-listings-management.modes.uams', $mode);
    // The host is right and the marker is not set, as on a live site just updated
    config()->set('aether-listings-management.production_marker', '');

    expect(app(ProductionCheck::class)->fix)->not->toBe('')
        ->and(widgetData()['productionFix'])->toBe($held ? app(ProductionCheck::class)->fix : '');
})->with([
    'a live silo' => ['live', true],
    'a silo asked to run dry' => ['dry-run', false],
]);

it('writes the time left in hours and minutes', function (): void {
    config()->set('aether-listings-management.modes.uams', 'live');
    Carbon::setTestNow(Carbon::parse('2026-03-10 17:30:15', 'UTC'));
    app(CreateQuotaStore::class)->pauseUntil(CreateQuota::nextReset(now()->getTimestamp()));

    expect(widgetData()['status']['detail'])->toBe('13 hours 29 minutes left')
        // Early in its minute, so an hour of the wrong length would change the label
        ->and(Values::arr(Values::arr(widgetData()['queue'])['hours'])[23] ?? null)->toBe(['hour' => 'Wed 11:30 AM CDT', 'jobs' => 0]);
});

it('takes the budget and a recorded wait given as text', function (): void {
    config()->set('aether-listings-management.create_budget', '5');
    Cache::put('gbp-listings:backed-off-until', '123');

    expect(widgetData()['quota']['budget'])->toBe(5)->and(app(SyncBackoff::class)->until())->toBe(123);
});

it('names a silo by a number', function (): void {
    config()->set('aether-listings-management.silos', [7 => config('aether-listings-management.silos.uams')]);

    expect(widgetData()['status']['state'])->toBe('off');
});

it('draws the consumption from the create counter, which resets at Pacific midnight', function (): void {
    config()->set('aether-listings-management.create_budget', 5);
    $store = app(CreateQuotaStore::class);
    // 23:59 Pacific on the 31st of October, the day before the clocks go back
    Carbon::setTestNow(Carbon::parse('2026-11-01 06:59:00', 'UTC'));
    $store->recordCreate('2026-10-31');
    $store->recordCreate('2026-10-31');
    $store->recordCreate('2026-10-25');

    $quota = widgetData()['quota'];

    expect([$quota['today'], $quota['budget'], $quota['resets']])->toBe([2, 5, 'Nov 1, 1:00 AM CST'])
        ->and(array_column($quota['days'], 'day'))->toBe(['2026-10-25', '2026-10-26', '2026-10-27', '2026-10-28', '2026-10-29', '2026-10-30', '2026-10-31'])
        ->and(array_column($quota['days'], 'created'))->toBe([1, 0, 0, 0, 0, 0, 2]);

    // Midnight Pacific, and then across the change, where the day is 25 hours long
    Carbon::setTestNow(Carbon::parse('2026-11-01 07:00:00', 'UTC'));
    expect([widgetData()['quota']['today'], widgetData()['quota']['resets']])->toBe([0, 'Nov 2, 2:00 AM CST']);

    Carbon::setTestNow(Carbon::parse('2026-11-02 07:30:00', 'UTC'));
    expect(array_column(widgetData()['quota']['days'], 'day'))->toContain('2026-11-01', '2026-10-31')->and(CreateQuota::day(now()->getTimestamp()))->toBe('2026-11-01');
});

it('counts the sync jobs the queue holds, by when they may start', function (): void {
    // Seconds into the minute, so a drifting hour would change a label
    Carbon::setTestNow(Carbon::parse('2026-03-10 17:00:50', 'UTC'));
    widgetJob(0);
    widgetJob(-7200);
    widgetJob(60);
    widgetJob(3600);
    widgetJob(86399);
    widgetJob(86400);
    widgetJob(0, name: 'App\\Jobs\\Other');
    widgetJob(0, queue: 'elsewhere');
    widgetJob(0, reserved: now()->getTimestamp());

    $queue = Values::arr(widgetData()['queue']);
    $hours = Values::arr($queue['hours']);

    expect([$queue['ready'], $queue['delayed'], $queue['atReset']])->toBe([2, 4, 0])
        ->and(array_column($hours, 'jobs'))->toBe([3, 1, ...array_fill(0, 21, 0), 1])
        ->and([$hours[0], $hours[23]])->toBe([['hour' => 'Tue 12:00 PM CDT', 'jobs' => 3], ['hour' => 'Wed 11:00 AM CDT', 'jobs' => 1]])
        ->and(app(QueuedSyncJobs::class)->read()['running'] ?? null)->toBe(1);
});

it('counts the jobs that wait for the reset while creates are paused', function (): void {
    $reset = CreateQuota::nextReset(now()->getTimestamp()) - now()->getTimestamp();
    app(CreateQuotaStore::class)->pauseUntil(now()->getTimestamp() + $reset);
    widgetJob($reset);
    widgetJob($reset - 60);
    widgetJob($reset - 61);
    widgetJob($reset + 60);
    widgetJob($reset + 61);

    expect(Values::arr(widgetData()['queue'])['atReset'])->toBe(3);
});

it('counts a job its worker lost as ready again', function (): void {
    config()->set('queue.connections.database.retry_after', 90);
    widgetJob(-200, reserved: now()->getTimestamp() - 90);
    widgetJob(-200, reserved: now()->getTimestamp() - 89);

    expect(app(QueuedSyncJobs::class)->read())->toBe(['waiting' => [now()->getTimestamp() - 200], 'running' => 1]);

    // No retry time means a reservation never lapses
    config()->set('queue.connections.database.retry_after');
    expect(app(QueuedSyncJobs::class)->read()['running'] ?? null)->toBe(2);
});

it('gives a job 60 seconds where the connection names no retry time', function (): void {
    config()->set('queue.connections.database', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);
    widgetJob(0, reserved: now()->getTimestamp() - 60);
    widgetJob(0, reserved: now()->getTimestamp() - 59);

    expect(app(QueuedSyncJobs::class)->read()['running'] ?? null)->toBe(1);
});

it('reads a retry time given as text', function (): void {
    config()->set('queue.connections.database.retry_after', '90.5');
    widgetJob(0, reserved: now()->getTimestamp() - 90);

    expect(app(QueuedSyncJobs::class)->read()['running'] ?? null)->toBe(0);
});

it('shows no widget with the sync switched off, even to a super user', function (): void {
    $user = User::make();

    if (! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its users in files.');
    }

    $user->email('super@example.com');
    $user->makeSuper();

    test()->actingAs($user);
    expect(app(ListingSyncWidget::class)->component())->not->toBeNull();

    config()->set('aether-listings-management.sync.enabled', false);
    expect(app(ListingSyncWidget::class)->component())->toBeNull();
});

it('reads the configured queue and table', function (): void {
    config()->set('aether-listings-management.sync.queue', ['connection' => 'other', 'name' => 'listings']);
    config()->set('queue.connections.other', ['driver' => 'database', 'table' => 'other_jobs', 'queue' => 'default', 'retry_after' => 90]);
    Schema::rename('jobs', 'other_jobs');
    DB::table('other_jobs')->insert(['queue' => 'listings', 'payload' => json_encode(['displayName' => SyncListingEntry::class]), 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);

    expect(app(QueuedSyncJobs::class)->read())->toBe(['waiting' => [0], 'running' => 0]);
});

it('gives no count, and never fails the dashboard, where the queue cannot be read', function (): void {
    Schema::drop('jobs');
    $spy = Log::spy();

    expect(widgetData()['queue'])->toBeNull();
    $spy->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $message === 'Listing sync queue could not be read.'
        && array_keys($context) === ['connection', 'error'] && $context['connection'] === null && $context['error'] !== '');

    config()->set('aether-listings-management.sync.queue.connection', 'sync');
    expect(app(QueuedSyncJobs::class)->read())->toBeNull();
});

it('reads a Redis queue without taking a job', function (): void {
    $sync = json_encode(['displayName' => SyncListingEntry::class]);
    $other = json_encode(['displayName' => 'App\\Jobs\\Other']);
    $redis = Mockery::mock(Connection::class);
    $redis->shouldReceive('command')->with('lrange', ['queues:default', 0, -1])->andReturn([$other, $sync]);
    $redis->shouldReceive('command')->with('zrangebyscore', ['queues:default:delayed', '-inf', '+inf', ['withscores' => true]])->andReturn([$sync.' ' => '500', $other => 600, $sync.'  ' => 'unknown']);
    $redis->shouldReceive('command')->with('zrangebyscore', ['queues:default:reserved', '-inf', '+inf', ['withscores' => true]])
        ->andReturn([$other => now()->getTimestamp() + 60, $sync => now()->getTimestamp() + 1, $sync.' ' => now()->getTimestamp() + 2, $sync.'  ' => now()->getTimestamp()]);
    $driver = Mockery::mock(RedisQueue::class);
    $driver->shouldReceive('getConnection')->andReturn($redis);
    $driver->shouldReceive('getQueue')->with(null)->andReturn('queues:default');
    Queue::shouldReceive('connection')->with(null)->andReturn($driver);

    expect(app(QueuedSyncJobs::class)->read())->toBe(['waiting' => [0, 500, 0, 0], 'running' => 2]);
});

it('gives no count for a Redis cluster', function (string $cluster): void {
    $driver = Mockery::mock(RedisQueue::class);
    $driver->shouldReceive('getConnection')->andReturn(Mockery::mock($cluster));
    Queue::shouldReceive('connection')->andReturn($driver);
    $spy = Log::spy();

    // Refused by what it is, not by a command failing
    expect(app(QueuedSyncJobs::class)->read())->toBeNull();
    $spy->shouldNotHaveReceived('warning');
})->with([PhpRedisClusterConnection::class, PredisClusterConnection::class]);

it('counts the last day of outcomes, past the entries the log lists', function (): void {
    $log = app(ActivityLog::class);
    $step = static function (string $code, Action $action): SyncStep {
        $item = new SyncItem($code, Kind::Location, 'uams');

        return new SyncStep($item, Mode::Live, new Outcome($item, Mode::Live, $action, 'Because'), null, false);
    };
    $log->record($step('old', Action::Create), 'e');
    Carbon::setTestNow(now()->addSecond());
    foreach (range(1, FileActivityLog::RECENT + 1) as $number) {
        $log->record($step("c{$number}", Action::Update), 'e');
    }
    $log->record($step('r', Action::Review), 'e');
    $log->record($step('n', Action::Noop), 'e');

    expect(widgetData()['outcomes'])->toBe(['create' => 1, 'update' => FileActivityLog::RECENT + 1, 'review' => 1, 'error' => 0])
        ->and(widgetData()['unreadable'])->toBeFalse();

    Carbon::setTestNow(now()->addSeconds(86399));
    expect(widgetData()['outcomes']['create'])->toBe(0)->and(widgetData()['outcomes']['update'])->toBe(FileActivityLog::RECENT + 1);

    // A write inside the day keeps what is a second short of a day old
    $log->record($step('kept', Action::Error), 'e');
    expect($log->counts(0)['update'])->toBe(FileActivityLog::RECENT + 1);

    // The next write drops what is over a day old
    Carbon::setTestNow(now()->addSecond());
    $log->record($step('late', Action::Error), 'e');
    expect($log->counts(0))->toBe(['create' => 0, 'update' => 0, 'review' => 0, 'error' => 2]);
});

it('registers the retry listener with the sync switched on', function (): void {
    expect(Event::getRawListeners()[JobExceptionOccurred::class] ?? [])->toContain(SyncBackoff::class);
})->covers(ServiceProvider::class);

it('ignores failures that do not put the listing sync into backoff', function (Throwable $exception, string $name, bool $failed, bool $handled): void {
    $job = test()->mock(Job::class);
    $job->allows('resolveName')->andReturn($name);
    $job->allows('hasFailed')->andReturn($failed);
    $job->allows('isDeletedOrReleased')->andReturn($handled);
    $job->allows('attempts')->andReturn(1);

    Event::dispatch(new JobExceptionOccurred('database', $job, $exception));

    expect(app(SyncBackoff::class)->until())->toBe(0);
})->with([
    'a permanent API error' => [new ApiException('No'), SyncListingEntry::class, false, false],
    'waiting for a new listing to appear' => [new RateLimitedException('Waiting', refused: false), SyncListingEntry::class, false, false],
    'a different queue job' => [new RateLimitedException('Slow down'), 'OtherJob', false, false],
    'a job abandoned by the worker' => [new RateLimitedException('Slow down'), SyncListingEntry::class, true, false],
    'a job already handled by another listener' => [new RateLimitedException('Slow down'), SyncListingEntry::class, false, true],
]);

it('shows a backoff only while the worker still has a retry for the refused job', function (int $attempts, int ...$waits): void {
    config()->set('aether-listings-management.modes.uams', 'dry-run');
    $google = new FakeTransport(static fn (string $method, string $url): HttpResponse => str_ends_with($url, '/token')
        ? FakeTransport::json(['access_token' => 'token'])
        : FakeTransport::json(['error' => ['message' => 'Slow down']], 429));
    app()->instance(Transport::class, $google);
    Queue::connection('database')->push(new SyncListingEntry('clinical_locations-west'));
    DB::table('jobs')->update(['attempts' => $attempts]);
    $worker = app('queue.worker');
    $worker->setCache(Cache::store());

    $options = new WorkerOptions;
    $backoff = app(SyncBackoff::class);
    foreach ($waits as $wait) {
        $worker->runNextJob('database', 'default', $options);
        $resume = now()->getTimestamp() + $wait;

        expect(DB::table('jobs')->value('available_at'))->toBe($resume)
            ->and($backoff->until())->toBe($resume)
            ->and(widgetData()['status']['state'])->toBe('backed-off');

        Carbon::setTestNow(now()->addSeconds($wait));
    }

    $worker->runNextJob('database', 'default', $options);

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($backoff->until())->toBe(0)
        ->and(widgetData()['status']['state'])->toBe('dry-run')
        ->and($google->writes())->toBe([]);
})->with([
    'fresh job' => [0, 30, 60, 120, 300],
    'job previously delayed without failing' => [8, 600, 600, 600, 600],
]);

it('keeps the later of two waits', function (): void {
    $backoff = app(SyncBackoff::class);
    $now = now()->getTimestamp();
    $backoff->record($now + 100);
    $backoff->record($now + 50);

    expect($backoff->until())->toBe($now + 100);
});
