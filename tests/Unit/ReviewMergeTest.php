<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewMerge;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * The rule for which observation of a review wins, case by case.
 *
 * @command  vendor/bin/pest tests/Unit/ReviewMergeTest.php
 */
function observation(string $edited = '2026-01-01', ?string $replied = null, ?string $state = null, ?string $violation = null, ?int $nanos = null, ?int $replyNanos = null): StoredReview
{
    $utc = new DateTimeZone('UTC');

    return new StoredReview(
        'locations/1',
        'r1',
        4,
        new DateTimeImmutable('2025-12-30', $utc),
        new DateTimeImmutable($edited, $utc),
        replyComment: $replied === null ? null : 'Reply of '.$replied,
        replyUpdatedAt: $replied === null ? null : new DateTimeImmutable($replied, $utc),
        replyState: $state,
        replyPolicyViolation: $violation,
        updatedNanos: $nanos,
        replyUpdatedNanos: $replyNanos,
    );
}

/** @return array{?string, ?string, ?bool, bool, bool, bool} */
function outcome(ReviewMerge $merge): array
{
    return [$merge->row->replyComment, $merge->newest?->replyComment, $merge->conflict, $merge->carried, $merge->brought, $merge->replaced];
}

it('orders a version by its time and then its nanoseconds', function (): void {
    expect(observation('2026-01-01 10:00:00.5')->version())->toBe('2026-01-01 10:00:00.500000000')
        ->and(observation('2026-01-01 10:00:00.5', nanos: 7)->version())->toBe('2026-01-01 10:00:00.500000007')
        ->and(observation()->replyVersion())->toBe('')
        ->and(observation(replied: '2026-01-02')->replyVersion())->toBe('2026-01-02 00:00:00.000000000')
        ->and(observation(replied: '2026-01-02', replyNanos: 7)->replyVersion())->toBe('2026-01-02 00:00:00.000000007');
});

it('lets a reply without nanoseconds stand for its whole microsecond', function (): void {
    expect(observation()->replyVersionCeiling())->toBe('')
        ->and(observation(replied: '2026-01-02')->replyVersionCeiling())->toBe('2026-01-02 00:00:00.000000999')
        ->and(observation(replied: '2026-01-02', replyNanos: 7)->replyVersionCeiling())->toBe('2026-01-02 00:00:00.000000007');
});

it('keeps the nanoseconds of the reply it takes', function (): void {
    $with = observation()->withReply(observation(replied: '2026-01-02', replyNanos: 7));

    expect($with->replyUpdatedNanos)->toBe(7)
        ->and($with->withReply(null)->replyUpdatedNanos)->toBeNull();
});

it('picks the stored version with the same nanoseconds before one stored without them', function (): void {
    $stored = [observation(nanos: 5), observation()];

    expect(ReviewMerge::same($stored, observation(nanos: 5)))->toBe(0)
        ->and(ReviewMerge::same($stored, observation()))->toBe(1)
        ->and(ReviewMerge::same($stored, observation(nanos: 6)))->toBe(1)
        ->and(ReviewMerge::same([observation(nanos: 5)], observation(nanos: 6)))->toBeNull()
        ->and(ReviewMerge::same([], observation()))->toBeNull();
});

it('says what a newest or new version takes', function (): void {
    $cases = [
        'a first version without a reply' => [null, observation(), [null, null, null, false, false, false]],
        'a first version with one' => [null, observation(replied: '2026-01-02'), ['Reply of 2026-01-02', null, false, false, true, false]],
        'an edit read without the reply' => [observation(replied: '2026-01-02'), observation('2026-01-03'), ['Reply of 2026-01-02', null, null, true, false, false]],
        'an edit read with the same reply' => [observation(replied: '2026-01-02'), observation('2026-01-03', '2026-01-02'), ['Reply of 2026-01-02', null, null, false, true, false]],
        'an edit read with an older reply' => [observation(replied: '2026-01-02'), observation('2026-01-03', '2026-01-01'), ['Reply of 2026-01-02', null, null, true, true, false]],
        'an edit read with a newer reply' => [observation(replied: '2026-01-02'), observation('2026-01-03', '2026-01-04'), ['Reply of 2026-01-04', null, false, false, true, false]],
        'another state for the same reply' => [observation(replied: '2026-01-02', state: 'PENDING'), observation(replied: '2026-01-02', state: 'APPROVED'), ['Reply of 2026-01-02', null, true, false, true, false]],
        'the same state where a reason is held' => [observation(replied: '2026-01-02', state: 'REJECTED', violation: 'SPAM'), observation(replied: '2026-01-02', state: 'REJECTED'), ['Reply of 2026-01-02', null, null, false, true, false]],
        'no state where one is held' => [observation(replied: '2026-01-02', state: 'REJECTED'), observation(replied: '2026-01-02'), ['Reply of 2026-01-02', null, null, false, true, false]],
    ];

    foreach ($cases as $case => [$newest, $seen, $expected]) {
        expect(outcome(ReviewMerge::of($seen, null, $newest, '')))->toBe($expected, $case);
    }
});

it('says what an older version leaves on the newest', function (): void {
    $cases = [
        'read without a reply' => [observation('2026-01-03', '2026-01-02'), observation(), [null, 'Reply of 2026-01-02', null, false, false, false]],
        'read with the same reply' => [observation('2026-01-03', '2026-01-02'), observation(replied: '2026-01-02'), ['Reply of 2026-01-02', 'Reply of 2026-01-02', null, false, true, false]],
        'read with a newer reply' => [observation('2026-01-03', '2026-01-02'), observation(replied: '2026-01-04'), ['Reply of 2026-01-04', 'Reply of 2026-01-04', false, false, true, true]],
        'read with the first reply seen' => [observation('2026-01-03'), observation(replied: '2026-01-02'), ['Reply of 2026-01-02', 'Reply of 2026-01-02', false, false, true, true]],
    ];

    foreach ($cases as $case => [$newest, $seen, $expected]) {
        expect(outcome(ReviewMerge::of($seen, null, $newest, '')))->toBe($expected, $case);
    }
});

it('drops a reply no newer than a confirmed deletion', function (): void {
    $deleted = observation(replied: '2026-01-02')->replyVersion();

    expect(ReviewMerge::of(observation(replied: '2026-01-02'), null, null, $deleted)->row->replyComment)->toBeNull()
        ->and(ReviewMerge::of(observation(replied: '2026-01-03'), null, null, $deleted)->row->replyComment)->toBe('Reply of 2026-01-03');
});
