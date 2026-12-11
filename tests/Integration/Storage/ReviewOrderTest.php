<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use UAMSWeb\Aether\People\ListingsManagement\Storage\CopyHash;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DatabaseReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\InMemoryReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewVersionRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewState;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FixedRetention;

/**
 * Which observation of a review wins when they arrive out of order.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/ReviewOrderTest.php
 */
dataset('ordering stores', [
    'in memory' => [InMemoryReviewStore::class],
    'database' => [DatabaseReviewStore::class],
]);

/**
 * The store under test, with a 30 day limit.
 */
function orderingStore(string $class): ReviewStore
{
    return match ($class) {
        InMemoryReviewStore::class => new InMemoryReviewStore(new FixedRetention(30)),
        default => new DatabaseReviewStore(new FixedRetention(30)),
    };
}

function moment(string $time): DateTimeImmutable
{
    return new DateTimeImmutable($time, new DateTimeZone('UTC'));
}

/**
 * One observation of the same review.
 *
 * @param  ?string  $replied  When the reply changed, or null for no reply.
 */
function seen(string $edited = '2026-01-01 10:00:00', string $text = 'First', ?string $replied = null, ?string $reply = null, ?string $state = null, ?string $violation = null, ?int $nanos = 0, ?int $replyNanos = 0): StoredReview
{
    return new StoredReview(
        'locations/1',
        'r1',
        4,
        moment('2025-12-30'),
        moment($edited),
        $text,
        replyComment: $reply,
        replyUpdatedAt: $replied === null ? null : moment($replied),
        replyState: $state,
        replyPolicyViolation: $violation,
        updatedNanos: $nanos,
        replyUpdatedNanos: $replyNanos,
    );
}

/**
 * Save observations in the order given, each a minute after the last.
 */
function observe(ReviewStore $store, StoredReview ...$observations): ?StoredReview
{
    foreach (array_values($observations) as $minute => $observation) {
        $store->save($observation, moment('2026-01-05 00:00:00')->modify("+{$minute} minutes"));
    }

    return $store->find('locations/1', 'r1');
}

beforeEach(function (): void {
    Artisan::call('migrate');
});

it('keeps the newer edit current when an older read finishes last, with one copy of each', function (string $class): void {
    $store = orderingStore($class);
    $older = seen(text: 'At 10:00');
    $newer = seen('2026-01-01 10:05:00', 'At 10:05');

    expect(observe($store, $older, $newer, $older, $newer)?->comment)->toBe('At 10:05')
        ->and(array_column($store->versions('locations/1', 'r1'), 'comment'))->toBe(['At 10:00', 'At 10:05']);
})->with('ordering stores');

it('keeps a known rejection when a read of the same reply carries no state', function (string $class): void {
    $store = orderingStore($class);
    $listed = seen(replied: '2026-01-02', reply: 'Thanks', state: 'REJECTED', violation: 'SPAM');

    expect(observe($store, $listed, seen(replied: '2026-01-02', reply: 'Thanks')))
        ->replyState->toBe('REJECTED')->replyPolicyViolation->toBe('SPAM')
        ->and(observe($store, seen(replied: '2026-01-03', reply: 'New words')))
        ->replyComment->toBe('New words')->replyState->toBeNull()->replyPolicyViolation->toBeNull();
})->with('ordering stores');

it('takes the state a list gives for a reply first read without one', function (string $class): void {
    $store = orderingStore($class);

    expect(observe($store, seen(replied: '2026-01-02', reply: 'Thanks'), seen(replied: '2026-01-02', reply: 'Thanks', state: 'APPROVED')))
        ->replyState->toBe('APPROVED')
        ->and($store->conflicts())->toBe([]);
})->with('ordering stores');

it('clears a deleted reply, ignores the old one and takes a new one', function (string $class): void {
    $store = orderingStore($class);
    $old = seen(replied: '2026-01-02', reply: 'Old');
    observe($store, $old);
    $store->deleteReply('locations/1', 'r1', moment('2026-01-03'));

    expect(observe($store, $old)?->replyComment)->toBeNull()
        ->and(observe($store, seen('2026-01-04', 'Edited', '2026-01-02', 'Old'))?->replyComment)->toBeNull()
        ->and(observe($store, seen(replied: '2026-01-03', reply: 'At the moment of deletion'))?->replyComment)->toBeNull()
        ->and(observe($store, seen(replied: '2026-01-04', reply: 'Fresh'), $old)?->replyComment)->toBe('Fresh');
})->with('ordering stores');

it('stays deleted where the reply was read before it was ever saved', function (string $class): void {
    $store = orderingStore($class);
    $store->deleteReply('locations/1', 'r1', moment('2026-01-03'));

    expect(observe($store, seen(replied: '2026-01-02', reply: 'Old'))?->replyComment)->toBeNull();
})->with('ordering stores');

it('keeps a reply written after the one deleted', function (string $class): void {
    $store = orderingStore($class);
    $newer = seen(replied: '2026-01-05', reply: 'Newer');
    observe($store, seen(replied: '2026-01-02', reply: 'Old'), $newer);
    $store->deleteReply('locations/1', 'r1', moment('2026-01-03'));
    // An earlier confirmation arriving late does not move the point back
    $store->deleteReply('locations/1', 'r1', moment('2026-01-01'));

    expect(observe($store, $newer)?->replyComment)->toBe('Newer')
        ->and(observe($store, seen(replied: '2026-01-02 12:00:00', reply: 'Between'))?->replyComment)->toBe('Newer');
})->with('ordering stores');

it('clears the reply named as deleted though it reads later than the confirmation', function (string $class): void {
    $store = orderingStore($class);
    $held = seen(replied: '2026-01-03 00:00:01', reply: 'Held');
    observe($store, $held);
    $store->deleteReply('locations/1', 'r1', moment('2026-01-03'), $held);

    expect(observe($store, $held)?->replyComment)->toBeNull();
})->with('ordering stores');

it('keeps a reply written after the named one, though before the confirmation', function (string $class): void {
    $store = orderingStore($class);
    $old = seen(replied: '2026-01-02 10:00:00', reply: 'Old');
    $newer = seen(replied: '2026-01-02 10:01:00', reply: 'Newer');
    observe($store, $old, $newer);
    $store->deleteReply('locations/1', 'r1', moment('2026-01-02 10:02:00'), $old);

    expect(observe($store, $newer)?->replyComment)->toBe('Newer');
})->with('ordering stores');

it('clears a deleted reply from earlier versions too', function (string $class): void {
    $store = orderingStore($class);
    $reply = ['replied' => '2026-01-02', 'reply' => 'Gone'];
    $store->save(seen('2026-01-20', 'Edited', ...$reply), moment('2026-01-01'));
    $store->save(seen(...$reply), moment('2026-01-20'));
    $store->deleteReply('locations/1', 'r1', moment('2026-01-21'));
    $store->purge(moment('2026-02-01'));

    expect($store->find('locations/1', 'r1'))->comment->toBe('First')->replyComment->toBeNull();
})->with('ordering stores');

it('does not renew a carried reply when an older copy of the review is read again', function (string $class, bool $withReply): void {
    $store = orderingStore($class);
    $reply = ['replied' => '2026-01-02', 'reply' => 'Thanks'];
    $store->save(seen(...$reply), moment('2026-01-01'));
    $store->save(seen('2026-01-11', 'Second'), moment('2026-01-11'));
    $store->save(seen('2026-01-21', 'Third'), moment('2026-01-21'));
    // An older version read late, with the reply or without it
    $store->save($withReply ? seen(...$reply) : seen('2026-01-11', 'Second'), moment('2026-01-30'));
    $store->purge(moment('2026-02-05'));

    expect($store->find('locations/1', 'r1'))->comment->toBe('Third')->replyComment->toBeNull()
        ->and(array_column($store->versions('locations/1', 'r1'), 'replyComment'))->toBe([null, null]);
})->with('ordering stores')->with(['with the reply' => true, 'without it' => false]);

it('forgets a deletion exactly when the limit has passed, with nothing stored', function (string $class): void {
    $store = orderingStore($class);
    $store->deleteReply('locations/1', 'r1', moment('2026-01-03'));
    $store->purge(moment('2026-02-02'));

    expect(observe($store, seen(replied: '2026-01-02', reply: 'Old'))?->replyComment)->toBe('Old');
})->with('ordering stores');

it('remembers a deletion for as long as the review is stored', function (string $class): void {
    $store = orderingStore($class);
    $store->save(seen(), moment('2026-02-20'));
    $store->deleteReply('locations/1', 'r1', moment('2026-01-03'));
    $store->purge(moment('2026-03-01'));

    expect(observe($store, seen(replied: '2026-01-02', reply: 'Old'))?->replyComment)->toBeNull();
})->with('ordering stores');

it('does not move a deletion back for an earlier confirmation', function (string $class): void {
    $store = orderingStore($class);
    $store->deleteReply('locations/1', 'r1', moment('2026-01-05'));
    $store->deleteReply('locations/1', 'r1', moment('2026-01-01'));

    expect(observe($store, seen(replied: '2026-01-03', reply: 'Old'))?->replyComment)->toBeNull();
})->with('ordering stores');

it('renews a carried reply that is read again', function (string $class, StoredReview $again): void {
    $store = orderingStore($class);
    $store->save(seen(replied: '2026-01-02', reply: 'Thanks'), moment('2026-01-01'));
    $store->save(seen('2026-01-11', 'Second'), moment('2026-01-11'));
    $store->save($again, moment('2026-01-12'));
    // The first copy expires, and the reply stays with the second
    $store->purge(moment('2026-02-01'));

    expect($store->find('locations/1', 'r1')?->comment)->toBe('Second')
        ->and($store->find('locations/1', 'r1')?->replyComment)->toBe($again->replyComment);
})->with('ordering stores')->with([
    'with its own version' => [fn (): StoredReview => seen('2026-01-11', 'Second', '2026-01-02', 'Thanks')],
    'a newer one, with an older version' => [fn (): StoredReview => seen(replied: '2026-01-09', reply: 'New')],
]);

it('clears everything about a carried reply when it expires, on the day', function (string $class): void {
    $store = orderingStore($class);
    $store->save(seen(replied: '2026-01-02', reply: 'Thanks', state: 'REJECTED', violation: 'SPAM', replyNanos: 5), moment('2026-01-01'));
    $store->save(seen('2026-01-20', 'Edited'), moment('2026-01-20'));
    $store->purge(moment('2026-01-31'));

    expect($store->find('locations/1', 'r1'))->comment->toBe('Edited')->replyComment->toBeNull()->replyUpdatedAt->toBeNull()
        ->replyUpdatedNanos->toBeNull()->replyState->toBeNull()->replyPolicyViolation->toBeNull();
})->with('ordering stores');

it('drops what was recorded about a review but its deletion, once no version is left', function (string $class): void {
    $store = orderingStore($class);
    $store->deleteReply('locations/1', 'r1', moment('2026-01-15'));
    $store->save(seen(replied: '2026-01-16', reply: 'Thanks', state: 'PENDING'), moment('2026-01-01'));
    $store->save(seen(replied: '2026-01-16', reply: 'Thanks', state: 'APPROVED'), moment('2026-01-01'));
    $store->saveState('locations/1', 'r1', new ReviewState('ann', moment('2026-01-02'), true, 'bob', moment('2026-01-02')));

    expect($store->conflicts())->toHaveCount(1)
        ->and($store->purge(moment('2026-01-31')))->toBe(1)
        ->and($store->state('locations/1', 'r1'))->toEqual(new ReviewState)
        ->and($store->conflicts())->toBe([])
        // The deletion itself is still remembered
        ->and(observe($store, seen('2026-02-01', 'Back', '2026-01-14', 'Old'))?->replyComment)->toBeNull();
})->with('ordering stores');

it('leaves no reply age behind once a reply has expired', function (): void {
    $store = new DatabaseReviewStore(new FixedRetention(30));
    $store->save(seen(replied: '2026-01-02', reply: 'Thanks'), moment('2026-01-01'));
    $store->save(seen('2026-01-20', 'Edited'), moment('2026-01-20'));
    $store->purge(moment('2026-01-31'));

    expect(ReviewVersionRecord::query()->whereNotNull('reply_stored_at')->count())->toBe(0)
        ->and(new ReflectionClass(DatabaseReviewStore::class)->getConstant('ATTEMPTS'))->toBe(3);
});

it('remembers the deletion of an old reply from when it was confirmed', function (string $class, bool $stored): void {
    $store = orderingStore($class);
    $old = seen(replied: '2026-01-02', reply: 'Old');

    if ($stored) {
        $store->save($old, moment('2026-03-03 11:00:00'));
    }

    $store->deleteReply('locations/1', 'r1', moment('2026-04-02 10:00:00'), $old);
    // An earlier confirmation arriving afterwards does not age the record
    $store->deleteReply('locations/1', 'r1', moment('2026-01-03'), $old);
    $store->purge(moment('2026-04-02 11:30:00'));

    expect(observe($store, seen('2026-01-05', 'Edited', '2026-01-02', 'Old'))?->replyComment)->toBeNull();
})->with('ordering stores')->with(['with the review stored' => true, 'with nothing stored' => false]);

it('keeps a reply deleted that was named from a copy without nanoseconds', function (string $class): void {
    $store = orderingStore($class);
    $store->save(seen(replied: '2026-01-02 00:00:00.123456', reply: 'Old', replyNanos: null), moment('2026-01-02'));
    $store->deleteReply('locations/1', 'r1', moment('2026-01-03'), $store->find('locations/1', 'r1'));

    expect(observe($store, seen(replied: '2026-01-02 00:00:00.123456', reply: 'Old', replyNanos: 789))?->replyComment)->toBeNull()
        ->and(observe($store, seen(replied: '2026-01-02 00:00:00.123457', reply: 'New'))?->replyComment)->toBe('New');
})->with('ordering stores');

it('forgets a deletion once the limit has passed', function (string $class): void {
    $store = orderingStore($class);
    $store->deleteReply('locations/1', 'r1', moment('2026-01-03'));
    $store->purge(moment('2026-03-01'));

    expect(observe($store, seen(replied: '2026-01-02', reply: 'Old'))?->replyComment)->toBe('Old');
})->with('ordering stores');

it('remembers a deletion through a purge that runs before the review is saved', function (string $class): void {
    $store = orderingStore($class);
    $store->deleteReply('locations/1', 'r1', moment('2026-01-03'));
    $store->purge(moment('2026-01-04'));

    expect(observe($store, seen(replied: '2026-01-02', reply: 'Old'))?->replyComment)->toBeNull();
})->with('ordering stores');

it('keeps the age of a reply carried to an edit read without it', function (string $class): void {
    $store = orderingStore($class);
    $store->save(seen(replied: '2026-01-02', reply: 'Thanks'), moment('2026-01-01'));
    $store->save(seen('2026-01-20', 'Edited'), moment('2026-01-29'));
    $store->save(seen('2026-01-21', 'Edited twice'), moment('2026-01-29'));

    expect($store->purge(moment('2026-02-01')))->toBe(1)
        ->and($store->find('locations/1', 'r1'))->comment->toBe('Edited twice')->replyComment->toBeNull()
        ->and(array_column($store->versions('locations/1', 'r1'), 'replyComment'))->toBe([null, null]);
})->with('ordering stores');

it('ages a reply with its version where the read brought it', function (string $class, bool $olderFirst): void {
    $store = orderingStore($class);
    $reply = ['replied' => '2026-01-02', 'reply' => 'Thanks'];

    if ($olderFirst) {
        $store->save(seen(...$reply), moment('2026-01-01'));
        $store->save(seen('2026-01-20', 'Edited', ...$reply), moment('2026-01-29'));
    } else {
        $store->save(seen('2026-01-20', 'Edited'), moment('2026-01-29'));
        $store->save(seen(...$reply), moment('2026-01-29'));
    }

    $store->purge(moment('2026-02-01'));

    expect($store->find('locations/1', 'r1')?->replyComment)->toBe('Thanks');
})->with('ordering stores')->with(['with the new version' => true, 'on an older version read late' => false]);

it('takes a reason for rejection given after the state', function (string $class): void {
    $store = orderingStore($class);

    expect(observe($store, seen(replied: '2026-01-02', reply: 'Thanks', state: 'REJECTED'), seen(replied: '2026-01-02', reply: 'Thanks', state: 'REJECTED', violation: 'SPAM'))?->replyPolicyViolation)->toBe('SPAM');
})->with('ordering stores');

it('takes a version stored without nanoseconds as the one read with them', function (string $class): void {
    $store = orderingStore($class);
    $time = '2026-01-01 10:00:00.123456';
    $stored = new StoredReview('locations/1', 'r1', 4, moment('2025-12-30'), moment($time), 'First', replyComment: 'Thanks', replyUpdatedAt: moment($time), replyState: 'REJECTED');
    $store->save($stored, moment('2026-01-01'));
    $store->save(seen($time, 'First', $time, 'Thanks', nanos: 789, replyNanos: 789), moment('2026-01-20'));

    expect($store->versions('locations/1', 'r1'))->toHaveCount(1)
        ->and($store->find('locations/1', 'r1'))->updatedNanos->toBe(789)->replyState->toBe('REJECTED')
        // The first date stands
        ->and($store->purge(moment('2026-02-01')))->toBe(1);
})->with('ordering stores');

it('keeps the latest review text and the latest reply when only one changed', function (string $class): void {
    $store = orderingStore($class);
    $first = seen(replied: '2026-01-02', reply: 'Reply one');
    $edited = seen('2026-01-04', 'Edited', '2026-01-02', 'Reply one');

    // A new reply seen by a job still holding the older text
    expect(observe($store, $first, $edited, seen(replied: '2026-01-05', reply: 'Reply two')))
        ->comment->toBe('Edited')->replyComment->toBe('Reply two')
        // A new edit seen without the reply keeps it
        ->and(observe($store, seen('2026-01-06', 'Edited again')))
        ->comment->toBe('Edited again')->replyComment->toBe('Reply two')
        // An older reply on a newer edit does not replace the newer reply
        ->and(observe($store, seen('2026-01-07', 'Third', '2026-01-02', 'Reply one'))?->replyComment)->toBe('Reply two')
        ->and(array_column($store->versions('locations/1', 'r1'), 'replyComment'))->toBe(['Reply two', 'Reply two', 'Reply two', 'Reply two']);
})->with('ordering stores');

it('keeps the reply seen with an older version in its history', function (string $class): void {
    $store = orderingStore($class);
    observe($store, seen('2026-01-04', 'Edited', '2026-01-05', 'Newest reply'), seen(replied: '2026-01-02', reply: 'Earlier reply'), seen());

    expect(array_column($store->versions('locations/1', 'r1'), 'replyComment'))->toBe(['Earlier reply', 'Newest reply']);
})->with('ordering stores');

it('compares edit times to the nanosecond', function (string $class): void {
    $store = orderingStore($class);
    $time = '2026-01-01 10:00:00.123456';

    expect(observe($store, seen($time, 'Later', nanos: 999), seen($time, 'Earlier', nanos: 1))?->comment)->toBe('Later')
        ->and($store->versions('locations/1', 'r1'))->toHaveCount(2)
        ->and(observe($store, seen($time, 'Later', $time, 'Later reply', nanos: 999, replyNanos: 999), seen($time, 'Later', $time, 'Earlier reply', nanos: 999, replyNanos: 1))?->replyComment)->toBe('Later reply');
})->with('ordering stores');

it('marks two states of one reply for a fresh read, and applies it to that version only', function (string $class): void {
    $store = orderingStore($class);
    $pending = seen(replied: '2026-01-02', reply: 'Thanks', state: 'PENDING');
    $rejected = seen(replied: '2026-01-02', reply: 'Thanks', state: 'REJECTED', violation: 'SPAM');

    expect(observe($store, $pending, $rejected)?->replyState)->toBe('PENDING')
        ->and($store->conflicts())->toBe([['location' => 'locations/1', 'reviewId' => 'r1']])
        // Reading the held state again settles nothing
        ->and(observe($store, $pending) instanceof StoredReview && $store->conflicts() !== [])->toBeTrue()
        ->and($store->resolveReply(seen(replied: '2026-01-01', reply: 'Other', state: 'APPROVED')))->toBeFalse()
        ->and($store->conflicts())->toHaveCount(1)
        ->and($store->resolveReply($rejected))->toBeTrue()
        ->and($store->find('locations/1', 'r1'))->replyState->toBe('REJECTED')->replyPolicyViolation->toBe('SPAM')
        ->and($store->conflicts())->toBe([]);
})->with('ordering stores');

it('drops the mark when the reply changes or is deleted', function (string $class, Closure $change): void {
    $store = orderingStore($class);
    observe($store, seen(replied: '2026-01-02', reply: 'Thanks', state: 'PENDING'), seen(replied: '2026-01-02', reply: 'Thanks', state: 'APPROVED'));
    $change($store);

    expect($store->conflicts())->toBe([]);
})->with('ordering stores')->with([
    'a newer reply' => [static fn (ReviewStore $store): ?StoredReview => observe($store, seen(replied: '2026-01-03', reply: 'Again'))],
    'a deletion' => [static fn (ReviewStore $store) => $store->deleteReply('locations/1', 'r1', moment('2026-01-03'))],
    'the review removed' => [static fn (ReviewStore $store) => $store->delete('locations/1', 'r1')],
    'the review purged' => [static fn (ReviewStore $store): int => $store->purge(moment('2026-03-01'))],
]);

it('drops the mark on a fresh read that shows no reply, leaving the one held', function (string $class): void {
    $store = orderingStore($class);
    observe($store, seen(replied: '2026-01-02', reply: 'Thanks', state: 'PENDING'), seen(replied: '2026-01-02', reply: 'Thanks', state: 'APPROVED'));

    expect($store->resolveReply(seen()))->toBeTrue()
        ->and($store->conflicts())->toBe([])
        ->and($store->find('locations/1', 'r1')?->replyComment)->toBe('Thanks');
})->with('ordering stores');

it('has no reply to resolve for a review it does not hold', function (string $class): void {
    expect(orderingStore($class)->resolveReply(seen(replied: '2026-01-02', reply: 'Thanks', state: 'APPROVED')))->toBeFalse();
})->with('ordering stores');

it('names a purged copy as it did before nanoseconds were kept', function (): void {
    expect(CopyHash::review(seen(nanos: 789)))->toBe(hash('sha256', serialize(['review', 'locations/1', 'r1', '2026-01-01 10:00:00.000000'])));
});

it('stores one history through two database connections, whichever saves first', function (string $first, string $secondText, string $thirdText): void {
    $file = tempnam(sys_get_temp_dir(), 'reviews');
    $default = config()->string('database.default');

    foreach (['one', 'two'] as $name) {
        config()->set("database.connections.{$name}", ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']);
    }

    try {
        Artisan::call('migrate', ['--database' => 'one']);
        DB::setDefaultConnection('one');
        observe(new DatabaseReviewStore(new FixedRetention), seen(text: 'Original'));

        // Both jobs hold their observation before either saves
        $one = seen('2026-01-02 00:00:00', $secondText);
        $two = $secondText === $thirdText ? $one : seen('2026-01-03 00:00:00', $thirdText);

        foreach ($first === 'one' ? ['one' => $one, 'two' => $two] : ['two' => $two, 'one' => $one] as $connection => $job) {
            DB::setDefaultConnection($connection);
            new DatabaseReviewStore(new FixedRetention)->save($job, moment('2026-01-05'));
        }

        $versions = new DatabaseReviewStore(new FixedRetention)->versions('locations/1', 'r1');

        expect(array_column($versions, 'comment'))->toBe($secondText === $thirdText ? ['Original', $secondText] : ['Original', $secondText, $thirdText]);
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('one');
        DB::purge('two');
        unlink($file);
    }
})->with([
    'two edits, older saved first' => ['one', 'Second', 'Third'],
    'two edits, newer saved first' => ['two', 'Second', 'Third'],
    'one edit twice' => ['one', 'Second', 'Second'],
]);
