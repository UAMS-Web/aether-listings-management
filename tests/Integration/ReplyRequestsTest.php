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

it('gives each change a number of its own', function (): void {
    $requests = new ReplyRequests;
    $numbers = [
        $requests->begin('accounts/1/locations/2/reviews/a'),
        $requests->begin('accounts/1/locations/2/reviews/a'),
        $requests->begin('accounts/1/locations/2/reviews/b'),
    ];

    expect(array_unique($numbers))->toHaveCount(3)
        ->and(min($numbers))->toBeGreaterThan(0);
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

it('keeps the number and the lock under names made from the review', function (): void {
    $review = 'accounts/1/locations/2/reviews/a';
    $requests = new ReplyRequests;
    $number = $requests->begin($review);

    expect(Cache::get('listings-management:reply-request:'.sha1($review)))->toBe($number)
        ->and(ReplyRequests::lockKey($review))->toBe('listings-management:reply-lock:'.sha1($review));
});

it('keeps the number for thirty days, so a waiting retry never outlives it', function (): void {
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

it('lets a send stand until a later change reaches Google', function (): void {
    $review = 'accounts/1/locations/2/reviews/a';
    $requests = new ReplyRequests;

    expect($requests->stands($review, 5))->toBeTrue();

    $requests->wrote($review, 5);

    expect(Cache::get('listings-management:reply-written:'.sha1($review)))->toBe(5)
        ->and($requests->stands($review, 5))->toBeTrue()
        ->and($requests->stands($review, 6))->toBeFalse();
});

it('reads the number of the last write where a store gives it back as text', function (): void {
    $review = 'accounts/1/locations/2/reviews/a';
    Cache::put('listings-management:reply-written:'.sha1($review), '5', 600);

    expect(new ReplyRequests()->stands($review, 5))->toBeTrue()
        ->and(new ReplyRequests()->stands($review, 6))->toBeFalse();
});
