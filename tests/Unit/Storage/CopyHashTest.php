<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\Storage\CopyHash;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DailyMetric;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * The names purged copies are blocked by. They are saved in the database, so
 * a change to how one is made would let purged copies back in.
 *
 * @command  vendor/bin/pest tests/Unit/Storage/CopyHashTest.php
 */
it('names a review version by its location, ID and update time in UTC', function (): void {
    $review = new StoredReview('locations/1', 'r1', 5, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-01 06:00:00.5 America/Chicago'));

    expect(CopyHash::review($review))
        ->toBe(hash('sha256', serialize(['review', 'locations/1', 'r1', '2026-01-01 12:00:00.500000'])));
});

it('names a metric value by its location, metric and day', function (): void {
    expect(CopyHash::metric(new DailyMetric('locations/1', 'CALL_CLICKS', '2026-01-02', 7)))
        ->toBe(hash('sha256', serialize(['metric', 'locations/1', 'CALL_CLICKS', '2026-01-02'])));
});

it('names a covered day by its location and day, apart from a metric value', function (): void {
    expect(CopyHash::coverage('locations/1', '2026-01-02'))
        ->toBe(hash('sha256', serialize(['coverage', 'locations/1', '2026-01-02'])));
});
