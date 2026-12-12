<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyRequests;

/**
 * The order of the changes asked of one review's reply.
 *
 * @command  vendor/bin/pest tests/Integration/ReplyRequestsTest.php
 */
covers(ReplyRequests::class);

it('numbers each change to a review from one, and counts the reviews apart', function (): void {
    $requests = new ReplyRequests;

    expect($requests->begin('accounts/1/locations/2/reviews/a'))->toBe(1)
        ->and($requests->begin('accounts/1/locations/2/reviews/a'))->toBe(2)
        ->and($requests->begin('accounts/1/locations/2/reviews/b'))->toBe(1)
        ->and($requests->begin('accounts/1/locations/2/reviews/a'))->toBe(3);
});

it('knows a change is current only until a later one is asked for', function (): void {
    $requests = new ReplyRequests;
    $first = $requests->begin('accounts/1/locations/2/reviews/a');

    expect($requests->isCurrent('accounts/1/locations/2/reviews/a', $first))->toBeTrue()
        ->and($requests->isCurrent('accounts/1/locations/2/reviews/b', $first))->toBeFalse();

    $second = $requests->begin('accounts/1/locations/2/reviews/a');

    expect($requests->isCurrent('accounts/1/locations/2/reviews/a', $first))->toBeFalse()
        ->and($requests->isCurrent('accounts/1/locations/2/reviews/a', $second))->toBeTrue();
});

it('keeps the counter and the lock under names made from the review', function (): void {
    $review = 'accounts/1/locations/2/reviews/a';
    $requests = new ReplyRequests;
    $requests->begin($review);

    expect(Cache::get('listings-management:reply-request:'.sha1($review)))->toBe(1)
        ->and(ReplyRequests::lockKey($review))->toBe('listings-management:reply-lock:'.sha1($review));
});

it('keeps the counter for thirty days, so a waiting retry never outlives it', function (): void {
    Date::setTestNow('2026-01-01 00:00:00');
    $review = 'accounts/1/locations/2/reviews/a';
    $requests = new ReplyRequests;
    $number = $requests->begin($review);

    Date::setTestNow('2026-01-30 23:59:59');
    expect($requests->isCurrent($review, $number))->toBeTrue();

    Date::setTestNow('2026-01-31 00:00:01');
    expect($requests->isCurrent($review, $number))->toBeFalse();
    Date::setTestNow();
});

it('does not reset a counter that is already kept', function (): void {
    $review = 'accounts/1/locations/2/reviews/a';
    Cache::put('listings-management:reply-request:'.sha1($review), 7, 600);

    expect((new ReplyRequests)->begin($review))->toBe(8);
});
