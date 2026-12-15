<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\Contracts\Addons\SettingsRepository;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;
use UAMSWeb\Aether\People\ListingsManagement\Access\InMemoryEntryScope;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\V4ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\WriteGate;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ReviewsController;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyAction;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyApproval;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyCloseout;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyRequests;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyStatus;
use UAMSWeb\Aether\People\ListingsManagement\Replies\RetryReviewReply;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReviewReplies;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ClosedReviewHistory;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DatabaseReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyHistoryRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewAssignmentRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeSettingsRepository;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FixedRetention;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

/**
 * What becomes of a review's reply work when the review expires here or Google removes it, and how its
 * history is found afterwards.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/ClosedReviewRepliesTest.php
 */
covers(ReplyCloseout::class, ClosedReviewHistory::class, ReplyHistory::class, ReplyRequests::class, ReviewReplies::class, DatabaseReviewStore::class, ReviewsController::class);

const CLOSED_REVIEW = 'accounts/1/locations/2/reviews/r1';

beforeEach(function (): void {
    Artisan::call('migrate');
});

/** The review store under test, keeping copies 30 days. */
function closingStore(): DatabaseReviewStore
{
    return new DatabaseReviewStore(new FixedRetention(30));
}

/**
 * Store a review of `locations/2`, first stored on the day given.
 */
function closingReview(string $id = 'r1', ?string $entry = 'west', string $stored = '2026-01-01', string $updated = '2026-01-01 10:00:00 UTC'): StoredReview
{
    $review = new StoredReview('locations/2', $id, 4, new DateTimeImmutable('2026-01-01 10:00:00 UTC'), new DateTimeImmutable($updated), 'Kind staff', reviewerName: 'A Person', locationEntryId: $entry);
    closingStore()->save($review, new DateTimeImmutable($stored));

    return $review;
}

/**
 * The steps of a review's history as `from>to by: text (version)`.
 *
 * @return list<string>
 */
function closedSteps(string $id = 'r1'): array
{
    return array_map(
        static fn (array $step): string => sprintf('%s>%s %s: %s (%s)', $step['from'] ?? 'none', $step['to'], $step['by'] ?? 'nobody', $step['comment'] ?? '-', $step['version'] ?? '-'),
        new ReplyHistory()->of('locations/2', $id),
    );
}

/**
 * A reply submitted for approval, with the review and its approval assigned to people.
 */
function inProgressReply(StoredReview $review): void
{
    config()->set('aether-listings-management.reviews.approval', true);
    $approval = new ReplyApproval;

    expect($approval->save($review, 'Thank you', 0, 'writer'))->toBeNull()
        ->and($approval->submit($review, 1, 'writer', new DateTimeImmutable('2026-01-02')))->toBeNull();

    ReviewAssignmentRecord::query()->create(['location' => 'locations/2', 'review_id' => $review->reviewId, 'assignee' => 'ann', 'approver' => 'ben', 'assigned_by' => 'lead', 'assigned_at' => '2026-01-02 00:00:00']);
}

/** Replies over a fake transport that takes every write, to the database store. */
function closingReplies(FakeTransport $transport): ReviewReplies
{
    $gateways = new Gateways;
    $silos = new Silos(['uams' => ['brand' => null, 'title_brand' => '', 'location_prefix' => null, 'accounts' => ['provider' => 'accounts/9', 'location' => 'accounts/1']]], ['uams' => 'live'], true);

    return new ReviewReplies(new V4ReviewsGateway($gateways->client($transport), $gateways->budget()), closingStore(), new WriteGate($silos));
}

/**
 * Sign in a user who may read reviews, limited to these entries.
 *
 * @param  ?list<string>  $entries  Null for no limit.
 * @param  list<string>  $permissions
 */
function historyReader(?array $entries, array $permissions = ['view reviews']): void
{
    $role = new FileRole;
    $user = User::make();

    if (! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its users in files.');
    }

    $role->handle('reader');
    $role->permissions(['access cp', ...$permissions]);
    Role::shouldReceive('find')->andReturn($role);
    $user->id('reader');
    $user->email('reader@example.com');
    $user->assignRole('reader');

    app()->instance(EntryScope::class, new InMemoryEntryScope(['reader' => $entries]));
    test()->actingAs($user);
}

/**
 * The history page's props.
 *
 * @return array<array-key, mixed>
 */
function closedHistoryPage(string $query = ''): array
{
    $page = Values::arr(test()->get(Values::str(cp_route('listings-management.reviews.history')).'?'.$query, ['X-Inertia' => 'true'])->assertOk()->json());

    expect($page['component'] ?? null)->toBe('listings-management::ReviewHistory');

    return Values::arr($page['props'] ?? null);
}

/**
 * The reviews the history page lists, as `location review: steps`.
 *
 * @return list<string>
 */
function closedListed(string $query = ''): array
{
    return array_values(array_map(
        static fn (mixed $row): string => sprintf(
            '%s %s: %s',
            Values::str(Values::arr($row)['location'] ?? null),
            Values::str(Values::arr($row)['reviewId'] ?? null),
            implode(',', array_map(static fn (mixed $step): string => Values::str(Values::arr($step)['to'] ?? null), Values::arr(Values::arr($row)['steps'] ?? null))),
        ),
        Values::arr(Values::arr(closedHistoryPage($query)['list'] ?? null)['rows'] ?? null),
    ));
}

it('closes a reply in progress when its review expires, keeping the text and the version in the history', function (): void {
    inProgressReply(closingReview());

    closingStore()->purge(new DateTimeImmutable('2026-02-05'));

    expect(new ReplyApproval()->find('locations/2', 'r1'))->toBeNull()
        ->and(ReviewAssignmentRecord::query()->count())->toBe(0)
        ->and(closedSteps())->toBe([
            'none>draft writer: Thank you (1)',
            'draft>submitted writer: Thank you (2)',
            'submitted>expired nobody: Thank you (2)',
        ]);
});

it('closes a reply as removed when Google removes the review, which tells it apart from expiry', function (): void {
    inProgressReply(closingReview());

    closingStore()->delete('locations/2', 'r1');

    expect(new ReplyApproval()->find('locations/2', 'r1'))->toBeNull()
        ->and(ReviewAssignmentRecord::query()->count())->toBe(0)
        ->and(array_slice(closedSteps(), -1))->toBe(['submitted>removed nobody: Thank you (2)']);
});

it('records why an assignment with no reply left the queue', function (string $reason): void {
    closingReview();
    ReviewAssignmentRecord::query()->create(['location' => 'locations/2', 'review_id' => 'r1', 'assignee' => 'ann', 'assigned_by' => 'lead', 'assigned_at' => '2026-01-02 00:00:00']);

    $reason === ReplyHistory::EXPIRED ? closingStore()->purge(new DateTimeImmutable('2026-02-05')) : closingStore()->delete('locations/2', 'r1');

    expect(closedSteps())->toBe(['none>'.$reason.' nobody: - (-)'])
        ->and(ReviewAssignmentRecord::query()->count())->toBe(0);
})->with([ReplyHistory::EXPIRED, ReplyHistory::REMOVED]);

it('ends the history of a reply already sent with the reason, holding no unsent text', function (): void {
    closingReview();
    new ReplyHistory()->record('locations/2', 'r1', 'Thank you', null, 'posted', 'sender');
    // An assignment emptied of people holds nobody to tell
    ReviewAssignmentRecord::query()->create(['location' => 'locations/2', 'review_id' => 'r1', 'assigned_by' => 'lead', 'assigned_at' => '2026-01-02 00:00:00']);

    closingStore()->purge(new DateTimeImmutable('2026-02-05'));

    expect(closedSteps())->toBe(['none>posted sender: Thank you (-)', 'none>expired nobody: - (-)']);
});

it('records nothing for a review nobody worked on, and closes nothing while a version is left', function (): void {
    closingReview('r1');
    closingReview('r2', stored: '2026-01-01');
    closingReview('r2', stored: '2026-01-20', updated: '2026-01-19 10:00:00 UTC');
    ReviewAssignmentRecord::query()->create(['location' => 'locations/2', 'review_id' => 'r2', 'assignee' => 'ann', 'assigned_by' => 'lead', 'assigned_at' => '2026-01-02 00:00:00']);

    closingStore()->purge(new DateTimeImmutable('2026-02-05'));

    expect(ReplyHistoryRecord::query()->count())->toBe(0)
        ->and(ReviewAssignmentRecord::query()->count())->toBe(1)
        ->and(closingStore()->find('locations/2', 'r2'))->toBeInstanceOf(StoredReview::class);
});

it('does not record a second reason for a review no longer stored', function (): void {
    inProgressReply(closingReview());
    closingStore()->delete('locations/2', 'r1');

    closingStore()->delete('locations/2', 'r1');

    expect(closedSteps())->toHaveCount(3);
});

it('sends no queued retry asked for before the review expired, even with the review stored again', function (string $reason, string $why): void {
    $transport = new FakeTransport(static fn (): null => null);
    $replies = closingReplies($transport);
    closingReview();
    $request = new ReplyRequests()->begin(CLOSED_REVIEW);

    $reason === ReplyHistory::EXPIRED ? closingStore()->purge(new DateTimeImmutable('2026-02-05')) : closingStore()->delete('locations/2', 'r1');
    // The reviewer edits the review, and the next read stores it again
    closingReview(stored: '2026-02-06', updated: '2026-02-06 10:00:00 UTC');

    $result = $replies->post(CLOSED_REVIEW, 'Thank you', 2, false, null, $request);

    expect($result->status)->toBe(ReplyStatus::Gone)
        ->and($result->message)->toBe('After the queued post was asked for, '.$why.', so it was not sent.')
        ->and($transport->writes())->toBe([])
        ->and(closedSteps())->toBe(['none>'.$reason.' nobody: Thank you (-)']);
})->with([
    [ReplyHistory::EXPIRED, 'the review expired here'],
    [ReplyHistory::REMOVED, 'Google removed the review'],
]);

it('sends no queued deletion asked for before the review expired', function (): void {
    $transport = new FakeTransport(static fn (): null => null);
    $replies = closingReplies($transport);
    closingReview();
    $request = new ReplyRequests()->begin(CLOSED_REVIEW);
    closingStore()->purge(new DateTimeImmutable('2026-02-05'));
    closingReview(stored: '2026-02-06', updated: '2026-02-06 10:00:00 UTC');

    expect($replies->delete(CLOSED_REVIEW, 2, false, null, $request)->status)->toBe(ReplyStatus::Gone)
        ->and($transport->writes())->toBe([]);
});

it('sends a change asked for after the review came back, and drops the retry from before', function (): void {
    $transport = new FakeTransport(static fn (string $method): ?HttpResponse => $method === 'PUT' ? FakeTransport::json(['comment' => 'Thanks again', 'updateTime' => '2026-02-07T10:00:00Z']) : null);
    $replies = closingReplies($transport);
    closingReview();
    $old = new ReplyRequests()->begin(CLOSED_REVIEW);
    closingStore()->purge(new DateTimeImmutable('2026-02-05'));
    closingReview(stored: '2026-02-06', updated: '2026-02-06 10:00:00 UTC');

    expect($replies->post(CLOSED_REVIEW, 'Thanks again')->status)->toBe(ReplyStatus::Sent)
        ->and(new ReplyRequests()->closed('locations/2'))->toBeNull()
        ->and($replies->post(CLOSED_REVIEW, 'Thank you', 2, false, null, $old)->status)->toBe(ReplyStatus::Superseded)
        ->and($transport->writes())->toHaveCount(1);
});

it('records the dropped retry, with the reason, when the queue runs it', function (): void {
    $transport = new FakeTransport(static fn (): null => null);
    $replies = closingReplies($transport);
    closingReview();
    $request = new ReplyRequests()->begin(CLOSED_REVIEW);
    closingStore()->purge(new DateTimeImmutable('2026-02-05'));
    closingReview(stored: '2026-02-06', updated: '2026-02-06 10:00:00 UTC');
    app()->instance(ReviewStore::class, closingStore());

    app()->call(new RetryReviewReply(ReplyAction::Post, CLOSED_REVIEW, 'Thank you', 2, null, $request)->handle(...), ['replies' => $replies]);

    expect($transport->writes())->toBe([])
        ->and(closedSteps())->toBe(['none>expired nobody: Thank you (-)']);
});

it('lists the history of a deleted review in scope, and nothing of the review itself', function (): void {
    inProgressReply(closingReview('r1', 'west'));
    inProgressReply(closingReview('r2', 'east'));
    inProgressReply(closingReview('r3', 'west'));
    closingStore()->delete('locations/2', 'r1');
    closingStore()->delete('locations/2', 'r2');
    historyReader(['west']);

    $props = closedHistoryPage();

    expect(closedListed())->toBe(['locations/2 r1: draft,submitted,removed'])
        ->and(Values::arr(Values::arr(Values::arr($props['list'])['rows'])[0])['listings'])->toBe(['west'])
        ->and(json_encode($props, JSON_THROW_ON_ERROR))->not->toContain('Kind staff')->not->toContain('A Person')
        ->and(Values::arr($props['list'])['total'])->toBe(1);
});

it('decides by the scope the reader has now', function (): void {
    inProgressReply(closingReview('r1', 'west'));
    closingStore()->delete('locations/2', 'r1');

    historyReader(['west']);
    expect(closedListed())->toHaveCount(1);

    historyReader(['east']);
    expect(closedListed())->toBe([]);

    historyReader([]);
    expect(closedListed())->toBe([]);
});

it('refuses a user who may not read reviews', function (): void {
    historyReader(null, []);

    test()->getJson(Values::str(cp_route('listings-management.reviews.history')))->assertForbidden();
});

it('shows a row recorded before rows named their entries only to those no scope limits', function (): void {
    ReplyHistoryRecord::query()->create(['location' => 'locations/2', 'review_id' => 'r9', 'comment' => 'Old', 'to_state' => 'posted', 'changed_by' => 'sender', 'changed_at' => '2026-01-01 00:00:00']);

    historyReader(['west']);
    expect(closedListed())->toBe([]);

    historyReader(null);
    expect(closedListed())->toBe(['locations/2 r9: posted']);
});

it('stops listing a deleted review once its history expires', function (): void {
    app()->instance(SettingsRepository::class, new FakeSettingsRepository(['reply_history_days' => 10, 'limit_retention' => false]));
    test()->travelTo('2026-01-01 00:00:00 UTC');
    inProgressReply(closingReview('r1', 'west'));
    closingStore()->delete('locations/2', 'r1');
    historyReader(['west']);

    expect(closedListed())->toHaveCount(1);

    test()->travelTo('2026-01-12 00:00:00 UTC');
    Artisan::call('listings-management:purge');

    expect(closedListed())->toBe([]);
});

it('lists nothing, and still records, on a site that has not migrated for the entries', function (): void {
    inProgressReply(closingReview('r1', 'west'));
    Schema::table('listings_reply_history', function (Blueprint $table): void {
        $table->dropIndex(['location_entry_id']);
        $table->dropIndex(['provider_entry_id']);
        $table->dropColumn(['location_entry_id', 'provider_entry_id']);
    });

    closingStore()->delete('locations/2', 'r1');
    historyReader(null);

    expect(array_slice(closedSteps(), -1))->toBe(['submitted>removed nobody: Thank you (2)'])
        ->and(closedListed())->toBe([]);
});

it('names a page past the end as the last one', function (): void {
    for ($review = 1; $review <= ClosedReviewHistory::PER_PAGE + 1; $review++) {
        ReplyHistoryRecord::query()->create(['location' => 'locations/2', 'review_id' => 'r'.$review, 'to_state' => 'removed', 'changed_at' => '2026-01-01 00:00:00']);
    }

    historyReader(null);
    $list = Values::arr(closedHistoryPage('page=9')['list']);

    expect($list['page'])->toBe(2)->and($list['pages'])->toBe(2)->and($list['total'])->toBe(ClosedReviewHistory::PER_PAGE + 1)
        ->and(Values::arr($list['rows']))->toHaveCount(1);
});

it('keeps listing a review to those in scope after a late retry records its end', function (): void {
    $transport = new FakeTransport(static fn (): null => null);
    $replies = closingReplies($transport);
    inProgressReply(closingReview('r1', 'west'));
    $request = new ReplyRequests()->begin(CLOSED_REVIEW);
    closingStore()->delete('locations/2', 'r1');

    expect($replies->post(CLOSED_REVIEW, 'Thank you', 2, false, null, $request)->status)->toBe(ReplyStatus::Gone);

    // The retry's row is the latest, and takes the entries from the rows before it
    historyReader(['west']);
    expect(closedListed())->toBe(['locations/2 r1: draft,submitted,removed,removed']);

    historyReader(['east']);
    expect(closedListed())->toBe([]);
});

it('lists a provider review to those whose scope covers the provider', function (): void {
    $review = new StoredReview('locations/2', 'r1', 4, new DateTimeImmutable('2026-01-01 10:00:00 UTC'), new DateTimeImmutable('2026-01-01 10:00:00 UTC'), 'Kind staff', locationEntryId: 'west', providerEntryId: 'doctor');
    closingStore()->save($review, new DateTimeImmutable('2026-01-01'));
    inProgressReply($review);
    closingStore()->delete('locations/2', 'r1');

    historyReader(['doctor']);
    expect(closedListed())->toHaveCount(1);

    historyReader(['west']);
    expect(closedListed())->toHaveCount(1);

    historyReader(['other']);
    expect(closedListed())->toBe([]);
});

it("names the review's newest entries when its versions expire together, whatever order they were stored in", function (): void {
    // The newer reading is stored first, so it has the lower row id
    closingReview('r1', 'east', stored: '2026-01-01', updated: '2026-01-10 10:00:00 UTC');
    closingReview('r1', 'west', stored: '2026-01-02', updated: '2026-01-01 10:00:00 UTC');
    ReviewAssignmentRecord::query()->create(['location' => 'locations/2', 'review_id' => 'r1', 'assignee' => 'ann', 'assigned_by' => 'lead', 'assigned_at' => '2026-01-02 00:00:00']);

    expect(closingStore()->purge(new DateTimeImmutable('2026-02-05')))->toBe(2);

    historyReader(['east']);
    expect(closedListed())->toBe(['locations/2 r1: expired']);

    historyReader(['west']);
    expect(closedListed())->toBe([]);
});

it('still deletes an expired review when its history row is refused, and reports it', function (): void {
    Exceptions::fake();
    inProgressReply(closingReview());
    $request = new ReplyRequests()->begin(CLOSED_REVIEW);
    DB::statement("CREATE TRIGGER refuse_history BEFORE INSERT ON listings_reply_history BEGIN SELECT RAISE(ABORT, 'refused'); END");

    expect(closingStore()->purge(new DateTimeImmutable('2026-02-05')))->toBe(1)
        ->and(closingStore()->find('locations/2', 'r1'))->toBeNull()
        ->and(new ReplyApproval()->find('locations/2', 'r1'))->toBeNull()
        ->and(new ReplyRequests()->closed(CLOSED_REVIEW))->toBe(ReplyHistory::EXPIRED)
        ->and(new ReplyRequests()->isCurrent(CLOSED_REVIEW, $request))->toBeFalse();

    Exceptions::assertReported(static fn (QueryException $exception): bool => str_contains($exception->getMessage(), 'refused'));
});

it('stops no retry when the deletion is rolled back', function (): void {
    closingReview();
    $request = new ReplyRequests()->begin(CLOSED_REVIEW);

    try {
        DB::transaction(static function (): never {
            new ReplyCloseout()->close('locations/2', 'r1', ReplyHistory::EXPIRED);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(new ReplyRequests()->closed(CLOSED_REVIEW))->toBeNull()
        ->and(new ReplyRequests()->isCurrent(CLOSED_REVIEW, $request))->toBeTrue();
});

it('sends no retry from before the deletion when the note of it is lost', function (): void {
    $transport = new FakeTransport(static fn (): null => null);
    $replies = closingReplies($transport);
    closingReview();
    $request = new ReplyRequests()->begin(CLOSED_REVIEW);
    closingStore()->purge(new DateTimeImmutable('2026-02-05'));
    closingReview(stored: '2026-02-06', updated: '2026-02-06 10:00:00 UTC');
    Cache::forget('listings-management:reply-request:'.sha1('locations/2/reviews/r1'));

    expect($replies->post(CLOSED_REVIEW, 'Thank you', 2, false, null, $request)->status)->toBe(ReplyStatus::Superseded)
        ->and($transport->writes())->toBe([]);
});

it('backfills the entries of a review still stored from its newest version, and drops them on the way back', function (): void {
    $migration = require dirname(__DIR__, 3).'/database/migrations/reviews/2026_12_14_000015_add_entries_to_listings_reply_history.php';

    if (! $migration instanceof Migration || ! method_exists($migration, 'up') || ! method_exists($migration, 'down')) {
        throw new RuntimeException('The migration file returns no migration.');
    }

    $migration->down();
    closingReview('r1', 'east', stored: '2026-01-01', updated: '2026-01-10 10:00:00 UTC');
    closingReview('r1', 'west', stored: '2026-01-02', updated: '2026-01-01 10:00:00 UTC');
    ReplyHistoryRecord::query()->insert([
        ['location' => 'locations/2', 'review_id' => 'r1', 'to_state' => 'posted', 'changed_at' => '2026-01-03 00:00:00'],
        ['location' => 'locations/2', 'review_id' => 'r9', 'to_state' => 'posted', 'changed_at' => '2026-01-03 00:00:00'],
    ]);

    $migration->up();

    expect(ReplyHistoryRecord::query()->orderBy('review_id')->get(['review_id', 'location_entry_id'])->toArray())->toBe([
        ['review_id' => 'r1', 'location_entry_id' => 'east'],
        ['review_id' => 'r9', 'location_entry_id' => null],
    ]);

    $migration->down();

    expect(Schema::hasColumn('listings_reply_history', 'location_entry_id'))->toBeFalse()
        ->and(Schema::hasColumn('listings_reply_history', 'provider_entry_id'))->toBeFalse();
});
