<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewState;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Timestamps;

/**
 * What people record about a review, and the column form of its times.
 *
 * @command  vendor/bin/pest tests/Unit/Storage/ReviewStateTest.php
 */
it('acknowledges without touching the flag', function (): void {
    $first = new DateTimeImmutable('2026-01-01');
    $later = new DateTimeImmutable('2026-01-02');
    $state = (new ReviewState)->flag(true, 'ann', $first)->acknowledge('bo', $later);

    expect($state)->toEqual(new ReviewState('bo', $later, true, 'ann', $first));
});

it('acknowledges whoever sets or clears the flag', function (): void {
    $at = new DateTimeImmutable('2026-01-01');

    expect((new ReviewState)->flag(false, 'ann', $at))->toEqual(new ReviewState('ann', $at, false, 'ann', $at));
});

it('waits for a reply when it has none, unless a person said otherwise', function (): void {
    $at = new DateTimeImmutable('2026-01-01');
    $open = new StoredReview('locations/1', 'r1', 5, $at, $at);
    $answered = new StoredReview('locations/1', 'r2', 5, $at, $at, replyComment: 'Thanks');

    expect((new ReviewState)->awaitsReply($open))->toBeTrue()
        ->and((new ReviewState)->awaitsReply($answered))->toBeFalse()
        ->and(new ReviewState(needsReply: false)->awaitsReply($open))->toBeFalse()
        ->and(new ReviewState(needsReply: true)->awaitsReply($answered))->toBeTrue();
});

it('writes times in UTC and reads them back', function (): void {
    $local = new DateTimeImmutable('2026-01-01 06:00:00.125000 America/Chicago');

    expect(Timestamps::column($local))->toBe('2026-01-01 12:00:00.125000')
        ->and(Timestamps::column(null))->toBeNull()
        ->and(Timestamps::read('2026-01-01 12:00:00.125000'))->toEqual($local)
        ->and(Timestamps::read(null))->toBeNull()
        ->and(Timestamps::cutoff($local, 30))->toBe('2025-12-02 12:00:00.125000');
});

it('reaches back no more than a thousand years, whatever the day count', function (): void {
    $now = new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC'));

    expect(Timestamps::cutoff($now, PHP_INT_MAX))->toBe('1026-09-01 00:00:00.000000');
});
