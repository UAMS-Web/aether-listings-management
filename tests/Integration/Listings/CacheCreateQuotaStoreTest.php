<?php

declare(strict_types=1);

use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuota;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\CacheCreateQuotaStore;

/**
 * The create quota kept in the cache. Each store reads a file cache of its own,
 * as a separate worker process would.
 *
 * @command  vendor/bin/pest tests/Integration/Listings/CacheCreateQuotaStoreTest.php
 */
covers(CacheCreateQuotaStore::class);

beforeEach(function (): void {
    $this->path = sys_get_temp_dir().'/'.uniqid('quota-', true);
});

afterEach(function (): void {
    Carbon::setTestNow();
    new Filesystem()->deleteDirectory($this->path);
});

function quotaStore(string $path): CacheCreateQuotaStore
{
    return new CacheCreateQuotaStore(new Repository(new FileStore(new Filesystem, $path)));
}

function quotaAt(string $path, string $time): CreateQuota
{
    Carbon::setTestNow($time);

    return new CreateQuota(quotaStore($path), 2, static fn (): int => Carbon::now()->getTimestamp());
}

it('keeps the count and the pause for another process', function (): void {
    Carbon::setTestNow('2026-11-02 12:00:00 America/Los_Angeles');
    $until = Carbon::now()->getTimestamp() + 60;
    quotaStore($this->path)->recordCreate('2026-11-02');
    quotaStore($this->path)->recordCreate('2026-11-02');
    quotaStore($this->path)->pauseUntil($until);

    expect(quotaStore($this->path)->created('2026-11-02'))->toBe(2)
        ->and(quotaStore($this->path)->created('2026-11-03'))->toBe(0)
        ->and(quotaStore($this->path)->pausedUntil())->toBe($until);

    Carbon::setTestNow(Carbon::now()->addSeconds(60));

    expect(quotaStore($this->path)->pausedUntil())->toBe(0);
});

it("keeps one day's count for nine days, so a week of them can be shown", function (): void {
    Carbon::setTestNow('2026-11-02 00:00:00 America/Los_Angeles');
    quotaStore($this->path)->recordCreate('2026-11-02');

    Carbon::setTestNow(Carbon::now()->addSeconds(777599));
    expect(quotaStore($this->path)->created('2026-11-02'))->toBe(1);

    Carbon::setTestNow(Carbon::now()->addSecond());
    expect(quotaStore($this->path)->created('2026-11-02'))->toBe(0);
});

it('reads numbers a store gives back as text', function (): void {
    $cache = new Repository(new FileStore(new Filesystem, $this->path));
    $cache->forever('gbp-listings:create-pause', '123');
    $cache->forever('gbp-listings:creates:2026-11-02', '4');

    expect(quotaStore($this->path)->pausedUntil())->toBe(123)
        ->and(quotaStore($this->path)->created('2026-11-02'))->toBe(4);
});

it('starts the count again at Pacific midnight, across both daylight saving changes', function (string $lastSecond, string $midnight): void {
    quotaAt($this->path, $lastSecond)->recordCreate();
    quotaAt($this->path, $lastSecond)->recordCreate();

    expect(quotaAt($this->path, $lastSecond)->resumeAt())->toBe(Carbon::parse($midnight)->getTimestamp())
        ->and(quotaAt($this->path, $midnight)->resumeAt())->toBeNull();
})->with([
    'clocks go back' => ['2026-11-01 23:59:59 -08:00', '2026-11-02 00:00:00 -08:00'],
    'the night before they go back' => ['2026-10-31 23:59:59 -07:00', '2026-11-01 00:00:00 -07:00'],
    'clocks go forward' => ['2027-03-14 23:59:59 -07:00', '2027-03-15 00:00:00 -07:00'],
]);

it('holds a pause until the next Pacific midnight on a day with an extra hour', function (): void {
    $until = quotaAt($this->path, '2026-11-01 00:30:00 -07:00')->pause();

    expect($until)->toBe(Carbon::parse('2026-11-02 00:00:00 -08:00')->getTimestamp())
        ->and(quotaAt($this->path, '2026-11-01 23:59:59 -08:00')->resumeAt())->toBe($until)
        ->and(quotaAt($this->path, '2026-11-02 00:00:00 -08:00')->resumeAt())->toBeNull();
});

it('is the store where the site binds none', function (): void {
    expect(app(CreateQuotaStore::class))->toBeInstanceOf(CacheCreateQuotaStore::class);
});
