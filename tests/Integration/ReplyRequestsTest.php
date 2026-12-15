<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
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

    // The number by location and review id, which a deletion also knows; the lock by the whole name
    expect(Cache::get('listings-management:reply-request:'.sha1('locations/2/reviews/a')))->toBe($number)
        ->and(ReplyRequests::lockKey($review))->toBe('listings-management:reply-lock:'.sha1($review));
});

it('numbers a name that is no review under the name itself', function (): void {
    $number = new ReplyRequests()->begin('not a review');

    expect(Cache::get('listings-management:reply-request:'.sha1('not a review')))->toBe($number);
});

it('holds a deletion in the place of the number, so no change asked for before it is current', function (): void {
    $review = 'accounts/1/locations/2/reviews/a';
    $requests = new ReplyRequests;
    $number = $requests->begin($review);

    $requests->close('locations/2', 'a', ReplyHistory::REMOVED);

    expect($requests->closed($review))->toBe(ReplyHistory::REMOVED)
        ->and($requests->isCurrent($review, $number))->toBeFalse()
        ->and($requests->closed('accounts/1/locations/2/reviews/b'))->toBeNull();

    $later = $requests->begin($review);

    expect($requests->closed($review))->toBeNull()
        ->and($requests->isCurrent($review, $later))->toBeTrue();
});

it('reads no reason from a number, nor from a word that is none', function (): void {
    $review = 'accounts/1/locations/2/reviews/a';
    $requests = new ReplyRequests;
    $requests->begin($review);

    expect($requests->closed($review))->toBeNull();

    Cache::put('listings-management:reply-request:'.sha1('locations/2/reviews/a'), 'canceled');

    expect($requests->closed($review))->toBeNull();
});

it('reads a number kept under the whole name before the number moved as no current one', function (): void {
    $review = 'accounts/1/locations/2/reviews/a';
    Cache::put('listings-management:reply-request:'.sha1($review), 7);

    expect(new ReplyRequests()->isCurrent($review, 7))->toBeFalse();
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
