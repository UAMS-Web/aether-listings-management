<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyChanges;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyRequests;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * The reply history's rows for what a read of Google finds changed in a reply: an edit or a reply made
 * in Google's own tools, and a rejection after Google took the reply.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/ReplyChangesTest.php
 */
covers(ReplyChanges::class, ReplyHistory::class);

/**
 * The review as Google returns it, with the reply given.
 */
function changedReview(?string $reply = 'Thanks', ?string $state = 'APPROVED', string $replied = '2026-01-03 00:00:00'): StoredReview
{
    return new StoredReview(
        'locations/1',
        'r1',
        2,
        new DateTimeImmutable('2026-01-01 00:00:00'),
        new DateTimeImmutable('2026-01-02 00:00:00'),
        'The reviewer wrote this',
        replyComment: $reply,
        replyUpdatedAt: $reply === null ? null : new DateTimeImmutable($replied),
        replyState: $reply === null ? null : $state,
        locationEntryId: 'entry-1',
    );
}

/**
 * Store a read through the class under test, as the sweep and the import do.
 */
function readChange(StoredReview $fresh): bool
{
    $store = app(ReviewStore::class);

    return new ReplyChanges()->saved($store, 'accounts/1', $fresh, static fn (): bool => $store->save($fresh, new DateTimeImmutable('2026-03-01')));
}

/**
 * Store a read and apply its reply's moderation state, as the import does when it reads a list again to
 * settle two states seen for one reply.
 */
function settleChange(StoredReview $fresh): bool
{
    $store = app(ReviewStore::class);

    return new ReplyChanges()->saved($store, 'accounts/1', $fresh, static function () use ($store, $fresh): bool {
        $store->save($fresh, new DateTimeImmutable('2026-03-01'));

        return $store->resolveReply($fresh);
    });
}

/**
 * The reply history of the review, step by step.
 *
 * @return list<array{comment: ?string, from: ?string, to: string, by: ?string}>
 */
function changeSteps(): array
{
    return array_map(static fn (array $row): array => ['comment' => $row['comment'], 'from' => $row['from'], 'to' => $row['to'], 'by' => $row['by']], new ReplyHistory()->of('locations/1', 'r1'));
}

beforeEach(function (): void {
    Artisan::call('migrate');
});

test('a reply Google rejects after taking it adds one row saying so, with no user, and a later read adds none', function (): void {
    readChange(changedReview(state: 'APPROVED'));
    settleChange(changedReview(state: 'REJECTED'));
    readChange(changedReview(state: 'REJECTED'));
    settleChange(changedReview(state: 'REJECTED'));

    expect(changeSteps())->toBe([['comment' => 'Thanks', 'from' => 'posted', 'to' => 'rejected', 'by' => null]]);
});

test('a reply still waiting for Google to review it that Google rejects adds the row', function (): void {
    readChange(changedReview(state: 'PENDING'));
    settleChange(changedReview(state: 'REJECTED'));

    expect(array_column(changeSteps(), 'to'))->toBe(['rejected']);
});

test('a single read that disagrees with the held state of the same reply adds no row until a read settles it', function (): void {
    readChange(changedReview(state: 'APPROVED'));
    readChange(changedReview(state: 'REJECTED'));

    expect(changeSteps())->toBe([])
        ->and(app(ReviewStore::class)->conflicts())->toBe([['location' => 'locations/1', 'reviewId' => 'r1']]);
});

test('a reply edited on Google adds one row with its new text', function (): void {
    readChange(changedReview('Thanks'));
    readChange(changedReview('Thanks for coming in', replied: '2026-01-04 00:00:00'));
    readChange(changedReview('Thanks for coming in', replied: '2026-01-04 00:00:00'));

    expect(changeSteps())->toBe([['comment' => 'Thanks for coming in', 'from' => 'posted', 'to' => 'changed', 'by' => null]]);
});

test('a reply added on Google to a stored review adds a row from no reply', function (): void {
    readChange(changedReview(null));
    readChange(changedReview('Written on Google'));

    expect(changeSteps())->toBe([['comment' => 'Written on Google', 'from' => null, 'to' => 'changed', 'by' => null]]);
});

test('a reply edited on Google and rejected at once adds both rows, the change first', function (): void {
    readChange(changedReview('Thanks'));
    readChange(changedReview('Thanks again', 'REJECTED', '2026-01-04 00:00:00'));

    expect(array_column(changeSteps(), 'to'))->toBe(['changed', 'rejected'])
        ->and(array_column(changeSteps(), 'comment'))->toBe(['Thanks again', 'Thanks again']);
});

test('a review stored for the first time adds no row, whatever its reply', function (): void {
    readChange(changedReview('Thanks', 'REJECTED'));

    expect(changeSteps())->toBe([]);
});

test('a read that finds the reply unchanged, or brings an older one, adds no row', function (): void {
    readChange(changedReview('Newer', replied: '2026-01-04 00:00:00'));
    readChange(changedReview('Newer', replied: '2026-01-04 00:00:00'));
    readChange(changedReview('Older', 'REJECTED', '2026-01-03 00:00:00'));
    readChange(changedReview(null));

    expect(changeSteps())->toBe([])
        ->and(app(ReviewStore::class)->find('locations/1', 'r1')?->replyComment)->toBe('Newer');
});

test("the add-on's own send, seen by a read before the send stores it, is not recorded again", function (): void {
    readChange(changedReview('Thanks'));
    // The send records its steps as it goes, before its read-back stores the reply
    new ReplyHistory()->record('locations/1', 'r1', 'Thanks again', 'posted', 'posted', 'Ann');
    new ReplyHistory()->record('locations/1', 'r1', 'Thanks again', 'posted', 'rejected', 'Ann');
    readChange(changedReview('Thanks again', 'REJECTED', '2026-01-04 00:00:00'));

    expect(array_column(changeSteps(), 'by'))->toBe(['Ann', 'Ann']);
});

test('a send the history shows as taken is still recorded as rejected when a later read finds it so', function (): void {
    readChange(changedReview('Thanks', 'PENDING'));
    new ReplyHistory()->record('locations/1', 'r1', 'Thanks', null, 'posted', 'Ann');
    settleChange(changedReview('Thanks', 'REJECTED'));

    expect(changeSteps()[1])->toBe(['comment' => 'Thanks', 'from' => 'posted', 'to' => 'rejected', 'by' => null]);
});

test('a reply edited back on Google to text an older row holds is recorded', function (): void {
    readChange(changedReview('First'));
    readChange(changedReview('Second', replied: '2026-01-04 00:00:00'));
    readChange(changedReview('First', replied: '2026-01-05 00:00:00'));

    expect(array_column(changeSteps(), 'comment'))->toBe(['Second', 'First']);
});

test('no row holds anything the reviewer wrote', function (): void {
    readChange(changedReview('Thanks'));
    readChange(changedReview('Thanks again', 'REJECTED', '2026-01-04 00:00:00'));

    expect(json_encode(new ReplyHistory()->of('locations/1', 'r1'), JSON_THROW_ON_ERROR))->not->toContain('The reviewer wrote this')
        ->and(changeSteps())->toHaveCount(2);
});

test('a read that is not stored records nothing and says so', function (): void {
    readChange(changedReview('Thanks'));
    $store = app(ReviewStore::class);
    $fresh = changedReview('Thanks again', replied: '2026-01-04 00:00:00');

    expect(new ReplyChanges()->saved($store, 'accounts/1', $fresh, static fn (): bool => false))->toBeFalse()
        ->and(changeSteps())->toBe([]);
});

test('a site that has not migrated the history stores the read and records nothing', function (): void {
    readChange(changedReview('Thanks'));
    Schema::drop('listings_reply_history');

    expect(readChange(changedReview('Thanks again', 'REJECTED', '2026-01-04 00:00:00')))->toBeTrue()
        ->and(app(ReviewStore::class)->find('locations/1', 'r1')?->replyComment)->toBe('Thanks again');
});

test('the newest step is read from the history, or none where there is none', function (): void {
    $history = new ReplyHistory;
    Date::setTestNow('2026-06-01 12:00:00');

    expect($history->last('locations/1', 'r1'))->toBeNull();

    $history->record('locations/1', 'r1', 'One', null, 'draft', 'Ann');
    $history->record('locations/1', 'r1', null, 'posted', 'deleted', 'Ann');

    $last = array_map(static fn (mixed $value): mixed => $value instanceof DateTimeImmutable ? $value->format('Y-m-d H:i:s') : $value, $history->last('locations/1', 'r1') ?? []);

    expect($last)->toBe(['comment' => null, 'to' => 'deleted', 'at' => '2026-06-01 12:00:00']);

    // Another review's rows, at the same location and under the same id elsewhere, are not this one's
    $history->record('locations/1', 'r2', 'Other', null, 'draft', 'Ann');
    $history->record('locations/2', 'r1', 'Elsewhere', null, 'draft', 'Ann');

    expect(array_column([$history->last('locations/1', 'r1') ?? []], 'to'))->toBe(['deleted']);

    Date::setTestNow();
});

test('a rejected reply edited on Google and rejected again adds both rows', function (): void {
    readChange(changedReview('Thanks', 'REJECTED'));
    readChange(changedReview('Thanks again', 'REJECTED', '2026-01-04 00:00:00'));

    expect(array_column(changeSteps(), 'to'))->toBe(['changed', 'rejected']);
});

test('text the newest row holds only as unsent or not confirmed is recorded when a read finds it live', function (string $step): void {
    readChange(changedReview('Thanks'));
    new ReplyHistory()->record('locations/1', 'r1', 'Pasted on Google', 'draft', $step, 'Ann');
    readChange(changedReview('Pasted on Google', replied: '2026-01-04 00:00:00'));

    expect(changeSteps()[1])->toBe(['comment' => 'Pasted on Google', 'from' => 'posted', 'to' => 'changed', 'by' => null]);
})->with(['approved', 'failed', 'canceled', 'superseded']);

test('text the newest row shows live on Google is not recorded again', function (string $step): void {
    readChange(changedReview('Thanks'));
    new ReplyHistory()->record('locations/1', 'r1', 'Thanks again', 'posted', $step, null);
    readChange(changedReview('Thanks again', replied: '2026-01-04 00:00:00'));

    expect(changeSteps())->toHaveCount(1);
})->with(['posted', 'changed', 'rejected']);

test('a read that meets a send still holding the reply stores the review and leaves the rows to the send', function (): void {
    readChange(changedReview('Thanks'));
    $store = app(ReviewStore::class);
    $fresh = changedReview('Thanks again', 'REJECTED', '2026-01-04 00:00:00');
    $lock = Cache::lock(ReplyRequests::lockKey('accounts/1/locations/1/reviews/r1'), 60);
    $lock->get();

    $held = 'not asked';

    $stored = new ReplyChanges(lockWait: 0)->saved($store, 'accounts/1', $fresh, static function (?StoredReview $before) use ($store, $fresh, &$held): bool {
        $held = $before?->replyComment;

        return $store->save($fresh, new DateTimeImmutable('2026-03-01'));
    });
    $lock->release();

    expect($stored)->toBeTrue()
        ->and($held)->toBe('Thanks')
        ->and($store->find('locations/1', 'r1')?->replyComment)->toBe('Thanks again')
        ->and(changeSteps())->toBe([]);
});

test('a read takes the lock of its own review, so a send to another review does not hold it up', function (): void {
    readChange(changedReview('Thanks'));
    $lock = Cache::lock(ReplyRequests::lockKey('accounts/1/locations/1/reviews/other'), 60);
    $lock->get();

    $store = app(ReviewStore::class);
    $fresh = changedReview('Thanks again', replied: '2026-01-04 00:00:00');

    new ReplyChanges(lockWait: 0)->saved($store, 'accounts/1', $fresh, static fn (): bool => $store->save($fresh, new DateTimeImmutable('2026-03-01')));
    $lock->release();

    expect(array_column(changeSteps(), 'to'))->toBe(['changed']);
});

test('a history that cannot be read is reported, and the review is stored all the same', function (): void {
    Exceptions::fake();
    readChange(changedReview('Thanks'));
    Schema::table('listings_reply_history', static function (Blueprint $table): void {
        $table->dropColumn('to_state');
    });

    expect(readChange(changedReview('Thanks again', replied: '2026-01-04 00:00:00')))->toBeTrue()
        ->and(app(ReviewStore::class)->find('locations/1', 'r1')?->replyComment)->toBe('Thanks again');

    Exceptions::assertReported(QueryException::class);
});

test('a read that changes no reply asks nothing of the history', function (): void {
    readChange(changedReview('Thanks'));
    $asked = 0;
    DB::listen(static function ($query) use (&$asked): void {
        $asked += str_contains($query->sql.json_encode($query->bindings), 'listings_reply_history') ? 1 : 0;
    });
    readChange(changedReview('Thanks'));
    $quiet = $asked;
    readChange(changedReview('Thanks again', replied: '2026-01-04 00:00:00'));

    expect($quiet)->toBe(0)
        ->and($asked)->toBeGreaterThan(0);
});

test('a review deleted between the save and the read after it records nothing', function (): void {
    readChange(changedReview('Thanks'));
    $store = app(ReviewStore::class);
    $fresh = changedReview('Thanks again', replied: '2026-01-04 00:00:00');

    $stored = new ReplyChanges()->saved($store, 'accounts/1', $fresh, static function () use ($store, $fresh): bool {
        $store->save($fresh, new DateTimeImmutable('2026-03-01'));
        $store->delete('locations/1', 'r1');

        return true;
    });

    expect($stored)->toBeTrue()
        ->and(app(ReviewStore::class)->find('locations/1', 'r1'))->toBeNull()
        ->and(changeSteps())->toBe([]);
});
