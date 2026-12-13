<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\CopyHash;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DatabaseReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\InMemoryReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\PurgedCopyRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyDraftRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewAssignmentRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewVersionRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewState;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FixedRetention;

/**
 * What every review store does, run against the in-memory and database stores.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/ReviewStoreTest.php
 */
/**
 * Build the store under test.
 *
 * @param  string  $class  The store's class name.
 * @param  FixedRetention  $retention  The limit it applies.
 */
function reviewStore(string $class, FixedRetention $retention): ReviewStore
{
    $store = new $class($retention);
    if (! $store instanceof ReviewStore) {
        throw new RuntimeException("{$class} is not a review store.");
    }

    return $store;
}

beforeEach(function (): void {
    Artisan::call('migrate');
});

dataset('review stores', [
    'in memory' => [InMemoryReviewStore::class],
    'database' => [DatabaseReviewStore::class],
]);

function at(string $time): DateTimeImmutable
{
    return new DateTimeImmutable($time, new DateTimeZone('UTC'));
}

function review(string $id = 'r1', string $updated = '2026-01-01 10:00:00.250000', ?string $comment = 'Kind staff', ?string $reply = null, string $location = 'locations/1'): StoredReview
{
    return new StoredReview($location, $id, 4, at('2025-12-30 09:00:00'), at($updated), $comment, replyComment: $reply);
}

it('returns a review with every field it was given', function (string $class): void {
    $store = reviewStore($class, new FixedRetention);
    $full = new StoredReview(
        'locations/1',
        'r1',
        5,
        at('2025-12-30 09:00:00.100000'),
        at('2026-01-01 10:00:00.200000'),
        'Kind staff',
        'A. Person',
        'https://example.com/photo.png',
        'Thank you',
        at('2026-01-02 11:00:00.300000'),
        'REJECTED',
        'Reason',
        'location-entry',
        'provider-entry',
    );

    expect($store->save($full, at('2026-01-03')))->toBeTrue()
        ->and($store->find('locations/1', 'r1'))->toEqual($full);
})->with('review stores');

it('returns a bare rating with its optional fields empty', function (string $class): void {
    $store = reviewStore($class, new FixedRetention);
    $bare = new StoredReview('locations/1', 'r1', 1, at('2025-12-30'), at('2025-12-30'));
    $store->save($bare, at('2026-01-03'));

    expect($store->find('locations/1', 'r1'))->toEqual($bare);
})->with('review stores');

it('keeps one row for a version fetched again, with the newer reply', function (string $class): void {
    $store = reviewStore($class, new FixedRetention);
    $store->save(review(), at('2026-01-02'));
    $store->save(review(reply: 'Thank you'), at('2026-01-20'));

    expect($store->versions('locations/1', 'r1'))->toHaveCount(1)
        ->and($store->find('locations/1', 'r1')?->replyComment)->toBe('Thank you')
        // The reply did not move the date: 30 days after the first fetch the copy goes
        ->and($store->purge(at('2026-02-01')))->toBe(1);
})->with('review stores');

it('keeps each edit of a review, oldest first, and finds the latest', function (string $class): void {
    $store = reviewStore($class, new FixedRetention);
    $store->save(review(updated: '2026-01-05 00:00:00', comment: 'Second'), at('2026-01-05'));
    $store->save(review(comment: 'First'), at('2026-01-02'));
    $store->save(review(id: 'r2', comment: 'Other review'), at('2026-01-02'));
    $store->save(review(comment: 'Other location', location: 'locations/2'), at('2026-01-02'));

    expect(array_column($store->versions('locations/1', 'r1'), 'comment'))->toBe(['First', 'Second'])
        ->and($store->find('locations/1', 'r1')?->comment)->toBe('Second')
        ->and($store->find('locations/1', 'missing'))->toBeNull()
        ->and($store->versions('locations/1', 'missing'))->toBe([]);
})->with('review stores');

it('purges what was first stored the limit ago and keeps what is newer', function (string $class): void {
    $store = reviewStore($class, new FixedRetention(30));
    $store->save(review(id: 'old'), at('2026-01-01 00:00:00'));
    $store->save(review(id: 'new'), at('2026-01-01 00:00:01'));

    expect($store->purge(at('2026-01-31 00:00:00')))->toBe(1)
        ->and($store->find('locations/1', 'old'))->toBeNull()
        ->and($store->find('locations/1', 'new'))->not->toBeNull();
})->with('review stores');

it('purges by a changed day count', function (string $class): void {
    $retention = new FixedRetention(30);
    $store = reviewStore($class, $retention);
    $store->save(review(), at('2026-01-01'));

    expect($store->purge(at('2026-01-09')))->toBe(0);

    $retention->limit = 7;

    expect($store->purge(at('2026-01-09')))->toBe(1);
})->with('review stores');

it('purges and blocks nothing with no limit', function (string $class): void {
    $retention = new FixedRetention(30);
    $store = reviewStore($class, $retention);
    $store->save(review(), at('2026-01-01'));
    $store->purge(at('2026-03-01'));

    $retention->limit = null;
    $store->save(review(id: 'r2'), at('2026-01-01'));

    expect($store->save(review(), at('2026-03-02')))->toBeTrue()
        ->and($store->purge(at('2030-01-01')))->toBe(0)
        ->and($store->find('locations/1', 'r2'))->not->toBeNull();
})->with('review stores');

it('refuses a purged copy while limited and takes its next edit', function (string $class): void {
    $store = reviewStore($class, new FixedRetention(30));
    $store->save(review(), at('2026-01-01'));
    $store->purge(at('2026-03-01'));

    expect($store->save(review(), at('2026-03-02')))->toBeFalse()
        ->and($store->save(review(reply: 'Late reply'), at('2026-03-02')))->toBeFalse()
        ->and($store->find('locations/1', 'r1'))->toBeNull()
        ->and($store->save(review(updated: '2026-02-20 00:00:00'), at('2026-03-02')))->toBeTrue()
        ->and($store->save(review(location: 'locations/2'), at('2026-03-02')))->toBeTrue();
})->with('review stores');

it('keeps workflow state across versions and drops it with the last one', function (string $class): void {
    $store = reviewStore($class, new FixedRetention(30));
    $state = (new ReviewState)->acknowledge('ann', at('2026-01-02 00:00:00.500000'))->flag(false, 'bo', at('2026-01-03'));

    expect($store->state('locations/1', 'r1'))->toEqual(new ReviewState)
        ->and($store->saveState('locations/1', 'r1', $state))->toBeFalse();

    $store->save(review(), at('2026-01-01'));
    $store->save(review(updated: '2026-01-15 00:00:00'), at('2026-01-15'));

    expect($store->saveState('locations/1', 'r1', $state))->toBeTrue()
        ->and($store->state('locations/1', 'r1'))->toEqual($state);

    $store->purge(at('2026-02-05'));
    expect($store->state('locations/1', 'r1'))->toEqual($state);

    $store->purge(at('2026-03-05'));
    expect($store->state('locations/1', 'r1'))->toEqual(new ReviewState);
})->with('review stores');

it('keeps a flag that asks for a reply', function (string $class): void {
    $store = reviewStore($class, new FixedRetention);
    $store->save(review(), at('2026-01-01'));
    $store->saveState('locations/1', 'r1', (new ReviewState)->flag(true, 'bo', at('2026-01-03')));

    expect($store->state('locations/1', 'r1')->needsReply)->toBeTrue();
})->with('review stores');

it('deletes every version and the state of one review only', function (string $class): void {
    $store = reviewStore($class, new FixedRetention);
    $state = (new ReviewState)->acknowledge('ann', at('2026-01-02'));

    foreach (['r1', 'r2'] as $id) {
        $store->save(review(id: $id), at('2026-01-01'));
        $store->save(review(id: $id, updated: '2026-01-04 00:00:00'), at('2026-01-04'));
        $store->saveState('locations/1', $id, $state);
    }

    $store->delete('locations/1', 'r1');

    expect($store->versions('locations/1', 'r1'))->toBe([])
        ->and($store->state('locations/1', 'r1'))->toEqual(new ReviewState)
        ->and($store->versions('locations/1', 'r2'))->toHaveCount(2)
        ->and($store->state('locations/1', 'r2'))->toEqual($state);
})->with('review stores');

it('starts a new count for a review deleted and fetched again', function (string $class): void {
    $store = reviewStore($class, new FixedRetention(30));
    $store->save(review(), at('2026-01-01'));
    $store->delete('locations/1', 'r1');

    expect($store->save(review(), at('2026-02-01')))->toBeTrue()
        ->and($store->purge(at('2026-02-02')))->toBe(0);
})->with('review stores');

it('is bound to the database store when reviews are on', function (): void {
    expect(app(ReviewStore::class))->toBeInstanceOf(DatabaseReviewStore::class);
});

it('keeps reviews apart by location and by review ID', function (string $class): void {
    $store = reviewStore($class, new FixedRetention);
    $store->save(review(), at('2026-01-05'));

    // Neither the same ID elsewhere nor another ID here is stored yet
    expect($store->saveState('locations/2', 'r1', new ReviewState(needsReply: true)))->toBeFalse()
        ->and($store->saveState('locations/1', 'r2', new ReviewState(needsReply: true)))->toBeFalse();

    $store->save(review(location: 'locations/2'), at('2026-01-05'));
    $store->save(review(id: 'r2'), at('2026-01-05'));
    $store->saveState('locations/1', 'r1', new ReviewState(needsReply: false));

    expect($store->state('locations/2', 'r1')->needsReply)->toBeNull()
        ->and($store->state('locations/1', 'r2')->needsReply)->toBeNull();

    $store->saveState('locations/2', 'r1', new ReviewState(needsReply: true));
    $store->saveState('locations/1', 'r2', new ReviewState(needsReply: true));
    $store->delete('locations/1', 'r1');

    expect($store->find('locations/1', 'r1'))->toBeNull()
        ->and($store->find('locations/2', 'r1'))->not->toBeNull()
        ->and($store->find('locations/1', 'r2'))->not->toBeNull()
        ->and($store->state('locations/2', 'r1')->needsReply)->toBeTrue()
        ->and($store->state('locations/1', 'r2')->needsReply)->toBeTrue();
})->with('review stores');

it('updates a copy stored again while there was no limit, once the limit is back', function (string $class): void {
    $retention = new FixedRetention(30);
    $store = reviewStore($class, $retention);
    $store->save(review(), at('2026-01-01'));
    $store->purge(at('2026-03-01'));

    $retention->limit = null;
    $store->save(review(), at('2026-03-02'));
    $retention->limit = 30;

    expect($store->save(review(), at('2026-03-03')))->toBeTrue();
})->with('review stores');

it('purges nothing for a day count older than any date', function (string $class): void {
    $store = reviewStore($class, new FixedRetention(PHP_INT_MAX));
    $store->save(review(), at('2026-01-01'));

    expect($store->purge(at('2026-03-01')))->toBe(0);
})->with('review stores');

it('refuses a copy the purge blocked while it was being saved', function (): void {
    $hash = CopyHash::review(review());

    // What a purge committing between the lookup and the insert leaves behind
    ReviewVersionRecord::creating(function () use ($hash): void {
        PurgedCopyRecord::query()->insertOrIgnore(['hash' => $hash, 'purged_at' => '2026-01-01 00:00:00']);
    });

    expect(new DatabaseReviewStore(new FixedRetention)->save(review(), at('2026-01-05')))->toBeFalse()
        ->and(ReviewVersionRecord::query()->count())->toBe(0);
});

it('lists each stored review of a location once, in order, and no other location', function (string $class): void {
    $store = reviewStore($class, new FixedRetention(0));
    $store->save(review('b'), at('2026-01-05'));
    $store->save(review('a'), at('2026-01-05'));
    $store->save(review('a', '2026-01-02 10:00:00.250000'), at('2026-01-05'));
    $store->save(review('z', location: 'locations/2'), at('2026-01-05'));

    expect($store->ids('locations/1'))->toBe(['a', 'b'])
        ->and($store->ids('locations/2'))->toBe(['z'])
        ->and($store->ids('locations/3'))->toBe([]);

    $store->delete('locations/1', 'a');

    expect($store->ids('locations/1'))->toBe(['b']);
})->with('review stores');

/** A reply held for a review, as the approval path writes one. */
function heldReply(string $location, string $id): void
{
    ReplyDraftRecord::query()->create(['location' => $location, 'review_id' => $id, 'comment' => 'Thank you', 'state' => 'draft', 'authors' => '["writer"]', 'written_by' => 'writer', 'review_hash' => str_repeat('a', 64), 'version' => 1]);
}

/**
 * @return list<string>
 */
function heldReplies(): array
{
    $held = [];

    foreach (ReplyDraftRecord::query()->orderBy('id')->get() as $row) {
        $held[] = Values::str($row->getAttributes()['location']).' '.Values::str($row->getAttributes()['review_id']);
    }

    return $held;
}

it('deletes the reply held for the review it deletes, and no other', function (): void {
    $store = reviewStore(DatabaseReviewStore::class, new FixedRetention);
    heldReply('locations/1', 'r1');
    heldReply('locations/1', 'r2');
    heldReply('locations/2', 'r1');

    $store->delete('locations/1', 'r1');

    expect(heldReplies())->toBe(['locations/1 r2', 'locations/2 r1']);
});

it('purges a held reply with the last version of its review, and keeps the rest', function (): void {
    $store = reviewStore(DatabaseReviewStore::class, new FixedRetention);
    $store->save(review('old'), at('2026-01-01'));
    $store->save(review('new'), at('2026-02-20'));
    heldReply('locations/1', 'old');
    heldReply('locations/1', 'new');

    $store->purge(at('2026-03-01'));

    expect(heldReplies())->toBe(['locations/1 new']);
});

/** An assignment row for one review. */
function assignmentOf(string $location, string $reviewId): void
{
    ReviewAssignmentRecord::query()->create(['location' => $location, 'review_id' => $reviewId, 'assignee' => 'ann', 'assigned_by' => 'lead', 'assigned_at' => at('2026-01-02')]);
}

/**
 * The reviews that still have an assignment.
 *
 * @return list<string>
 */
function assigned(): array
{
    return array_values(array_map(static fn (ReviewAssignmentRecord $row): string => Values::str($row->getAttribute('location')).' '.Values::str($row->getAttribute('review_id')), ReviewAssignmentRecord::query()->orderBy('location')->orderBy('review_id')->get()->all()));
}

it('deletes the assignment of a deleted review, and of no other', function (): void {
    $store = reviewStore(DatabaseReviewStore::class, new FixedRetention);
    assignmentOf('locations/1', 'r1');
    assignmentOf('locations/1', 'r2');
    assignmentOf('locations/2', 'r1');

    $store->delete('locations/1', 'r1');

    expect(assigned())->toBe(['locations/1 r2', 'locations/2 r1']);
});

it('purges the assignments of reviews with no version left', function (): void {
    $store = reviewStore(DatabaseReviewStore::class, new FixedRetention(30));
    $store->save(review(), at('2026-01-01'));
    $store->save(review('r2'), at('2026-01-20'));
    assignmentOf('locations/1', 'r1');
    assignmentOf('locations/1', 'r2');

    $store->purge(at('2026-02-05'));

    expect(assigned())->toBe(['locations/1 r2']);
});
