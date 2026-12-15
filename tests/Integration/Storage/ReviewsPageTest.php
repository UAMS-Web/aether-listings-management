<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\Auth\UserCollection;
use Statamic\CP\Navigation\Nav as Navigation;
use Statamic\CP\Navigation\NavItem;
use Statamic\Entries\Entry;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\CP\Toast;
use Statamic\Facades\Entry as Entries;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;
use UAMSWeb\Aether\People\ListingsManagement\Access\InMemoryEntryScope;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewPolicy;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ReplyTemplatesController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ReviewAssignmentsController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ReviewsController;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ListingAccounts;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyAction;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyApproval;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyGuardrail;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyState;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyStatus;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyTemplates;
use UAMSWeb\Aether\People\ListingsManagement\Replies\RetryReviewReply;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReviewReplies;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ReviewAssignments;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ReviewFilters;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ReviewList;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyAcknowledgementRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyDraftRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyTemplateRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewAssignmentRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewImportRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewSweepRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;

/**
 * The reviews page: what a user sees there, and what that user may do.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/ReviewsPageTest.php
 */
covers(ReviewsController::class, RetryReviewReply::class, ReviewList::class, ReviewFilters::class, ReplyGuardrail::class, ReplyApproval::class, ReplyHistory::class, ReplyTemplates::class, ReplyTemplatesController::class, ReviewAssignmentsController::class, ReviewAssignments::class, ReviewReplies::class, ListingAccounts::class, ServiceProvider::class);

const PAGE_READER = ['view reviews'];

const PAGE_EDITOR = ['view reviews', 'manage review reply templates'];

const PAGE_REPLIER = ['view reviews', 'create review replies', 'send review replies'];

const PAGE_WORKER = [...PAGE_REPLIER, 'acknowledge reviews', 'flag reviews as needing a reply'];

/**
 * Sign in a user holding only these permissions, limited to these entries.
 *
 * @param  array<array-key, mixed>  $permissions  Permission names.
 * @param  ?list<string>  $entries  Null for no limit.
 */
function reviewer(array $permissions, ?array $entries = null): FileUser
{
    $role = new FileRole;
    $user = User::make();

    if (! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its users in files.');
    }

    $role->handle('reviewer');
    $role->permissions(['access cp', ...array_values(array_filter($permissions, is_string(...)))]);
    Role::shouldReceive('find')->andReturn($role);
    $user->id('reviewer');
    $user->email('reviewer@example.com');
    $user->assignRole('reviewer');

    app()->instance(EntryScope::class, new InMemoryEntryScope(['reviewer' => $entries]));
    test()->actingAs($user);

    return $user;
}

/**
 * Store a review of the listing `locations/2`, unless another is named.
 *
 * @param  array<string, mixed>  $with  Named arguments of `StoredReview` to set.
 */
function onPage(string $id, array $with = []): void
{
    app(ReviewStore::class)->save(app()->make(StoredReview::class, [
        'location' => 'locations/2',
        'reviewId' => $id,
        'rating' => 4,
        'createdAt' => new DateTimeImmutable('2026-03-01 12:00:00 UTC'),
        'updatedAt' => new DateTimeImmutable('2026-03-01 12:00:00 UTC'),
        'comment' => 'Kind staff',
        'reviewerName' => 'A Person',
        'locationEntryId' => 'west',
        ...$with,
    ]), new DateTimeImmutable('2026-03-20'));
}

/**
 * The page's props for this query string.
 *
 * @return array<array-key, mixed>
 */
function reviewsProps(string $query = ''): array
{
    $page = Values::arr(test()->get(Values::str(cp_route('listings-management.reviews')).'?'.$query, ['X-Inertia' => 'true'])->assertOk()->json());

    expect($page['component'] ?? null)->toBe('listings-management::Reviews');

    return Values::arr($page['props'] ?? null);
}

/**
 * The review ids the page lists for this query string, in order.
 *
 * @return list<string>
 */
function listed(string $query = ''): array
{
    return array_values(array_map(
        static fn (mixed $row): string => Values::str(Values::arr($row)['reviewId'] ?? null),
        Values::arr(Values::arr(reviewsProps($query)['list'] ?? null)['rows'] ?? null),
    ));
}

/**
 * Record the account of `locations/2`, and answer Google with these.
 */
function googleAnswers(?HttpResponse $put = null): FakeTransport
{
    ReviewImportRecord::query()->create(['account' => 'accounts/1', 'listing' => 'locations/2', 'location_entry_id' => 'west', 'status' => 'done']);

    $transport = new FakeTransport(static fn (string $method, string $url): ?HttpResponse => match (true) {
        $method === 'PUT' => $put ?? FakeTransport::json(['comment' => 'Thank you', 'updateTime' => '2026-03-21T10:00:00Z']),
        $method === 'DELETE' => FakeTransport::json([]),
        $method === 'GET' && str_contains($url, '/reviews') => FakeTransport::json(['reviews' => []]),
        default => null,
    });

    app()->instance(Transport::class, $transport);
    app()->instance(Credentials::class, new Credentials('client-id', 'client-secret', 'refresh-token'));
    app()->instance(Silos::class, new Silos(['uams' => ['brand' => null, 'title_brand' => '', 'location_prefix' => null, 'accounts' => ['provider' => 'accounts/9', 'location' => 'accounts/1']]], ['uams' => 'live'], true));

    return $transport;
}

/**
 * The requests that changed something at Google.
 *
 * @return list<string> Method and URL.
 */
function written(FakeTransport $transport): array
{
    $writes = [];

    foreach ($transport->requests as $request) {
        if (in_array($request['method'], ['PUT', 'DELETE'], true)) {
            $writes[] = $request['method'].' '.$request['url'];
        }
    }

    return $writes;
}

/**
 * @param  array<array-key, mixed>  $data
 * @return TestResponse<Response>
 */
function act(string $action, array $data = [], string $id = 'r1'): TestResponse
{
    return test()->from(Values::str(cp_route('listings-management.reviews')))
        ->post(Values::str(cp_route('listings-management.reviews.'.$action)), ['location' => 'locations/2', 'review' => $id, ...$data]);
}

/**
 * The same action asked for as JSON, where a refusal is a 403 and not the Control Panel's redirect.
 *
 * @param  array<array-key, mixed>  $data
 */
function refused(string $action, array $data = [], string $id = 'r1'): void
{
    test()->postJson(Values::str(cp_route('listings-management.reviews.'.$action)), ['location' => 'locations/2', 'review' => $id, ...$data])->assertForbidden();
}

/**
 * Give these entries these titles.
 *
 * @param  array<string, string>  $titles
 */
function titled(array $titles): void
{
    Entries::shouldReceive('find')->andReturnUsing(static function (string $id) use ($titles): MockInterface {
        $entry = Mockery::mock(Entry::class);
        $entry->shouldReceive('get')->with('title')->andReturn($titles[$id] ?? null);

        return $entry;
    });
}

/**
 * Expect these success toasts, in any order.
 */
function expectToasts(string ...$messages): void
{
    // The Control Panel reads the toasts while answering any request
    Toast::shouldReceive('toArray')->andReturn([]);
    Toast::shouldReceive('clear');

    foreach ($messages as $message) {
        Toast::shouldReceive('success')->once()->with($message);
    }
}

/** A reply with both statements ticked. */
const CONFIRMED_REPLY = ['comment' => 'Thank you', 'checklist' => ['no_patient', 'no_health_information']];

beforeEach(function (): void {
    Artisan::call('migrate');
    Date::setTestNow('2026-03-21 09:00:00');
});

test('a user scoped to one location is shown its reviews and no others', function (): void {
    onPage('r1');
    onPage('r2', ['locationEntryId' => 'east']);
    onPage('r3', ['locationEntryId' => null]);
    reviewer(PAGE_READER, ['west']);

    $props = reviewsProps();

    expect(listed())->toBe(['r1'])
        ->and(Values::arr($props['list'])['total'])->toBe(1)
        ->and(Values::arr($props['options']))->toBe(['locations' => [['value' => 'west', 'label' => 'west']], 'providers' => []])
        ->and($props['unconfigured'])->toBeFalse();
});

test('an action on a review outside the scope is refused and changes nothing', function (string $action, array $data): void {
    onPage('r1', ['locationEntryId' => 'east']);
    $transport = googleAnswers();
    reviewer(PAGE_WORKER, ['west']);

    refused($action, $data);

    expect(written($transport))->toBe([])
        ->and(app(ReviewStore::class)->state('locations/2', 'r1')->acknowledgedBy)->toBeNull()
        ->and(ReplyAcknowledgementRecord::query()->count())->toBe(0);
})->with([
    'reply' => ['reply', CONFIRMED_REPLY],
    'delete' => ['delete-reply', []],
    'acknowledge' => ['acknowledge', []],
    'flag' => ['flag', ['needs_reply' => true]],
]);

test('an action on a review that is not stored is refused the same way', function (): void {
    reviewer(PAGE_WORKER);

    refused('acknowledge', [], 'gone');
});

test('a user without the permission is refused the action', function (string $action, array $data, array $permissions): void {
    onPage('r1');
    $transport = googleAnswers();
    reviewer($permissions);

    refused($action, $data);

    expect(written($transport))->toBe([])
        ->and(app(ReviewStore::class)->state('locations/2', 'r1')->acknowledgedBy)->toBeNull();
})->with([
    'reply without create' => ['reply', CONFIRMED_REPLY, ['view reviews', 'send review replies']],
    'delete without send' => ['delete-reply', [], ['view reviews', 'create review replies']],
    'acknowledge' => ['acknowledge', [], PAGE_REPLIER],
    'flag' => ['flag', ['needs_reply' => true], PAGE_REPLIER],
]);

test('a user without view reviews gets no page', function (): void {
    onPage('r1');
    reviewer([]);

    $this->getJson(Values::str(cp_route('listings-management.reviews')))->assertForbidden();
});

test('the page says which controls the user holds', function (array $permissions, array $can): void {
    reviewer($permissions);

    expect(reviewsProps()['can'])->toBe($can);
})->with([
    'reader' => [PAGE_READER, ['reply' => false, 'acknowledge' => false, 'flag' => false]],
    'send without create' => [['view reviews', 'send review replies', 'acknowledge reviews'], ['reply' => false, 'acknowledge' => true, 'flag' => false]],
    'create without send' => [['view reviews', 'create review replies', 'flag reviews as needing a reply'], ['reply' => false, 'acknowledge' => false, 'flag' => true]],
    'worker' => [PAGE_WORKER, ['reply' => true, 'acknowledge' => true, 'flag' => true]],
]);

test('an unconfigured site shows a scoped user nothing', function (): void {
    onPage('r1');
    reviewer(PAGE_READER);
    app()->offsetUnset(EntryScope::class);

    $props = reviewsProps();

    expect($props['unconfigured'])->toBeTrue()
        ->and($props['list'])->toBeNull()
        ->and($props['options'])->toBeNull();
});

test('a row carries the review, its reply and its state', function (): void {
    onPage('r1', ['providerEntryId' => 'ann', 'replyComment' => 'Thank you', 'replyState' => 'REJECTED', 'replyPolicyViolation' => 'PII', 'replyUpdatedAt' => new DateTimeImmutable('2026-03-02')]);
    onPage('r2', ['reviewerAnonymous' => true, 'createdAt' => new DateTimeImmutable('2026-02-01'), 'comment' => null]);
    reviewer(PAGE_READER);

    $rows = Values::arr(Values::arr(reviewsProps()['list'])['rows']);

    expect($rows[0])->toBe([
        'location' => 'locations/2',
        'reviewId' => 'r1',
        'rating' => 4,
        'comment' => 'Kind staff',
        'reviewer' => 'A Person',
        'createdAt' => '2026-03-01',
        'locationTitle' => 'west',
        'providerTitle' => 'ann',
        // An entry with no title has no name to fill a template with
        'names' => ['location' => null, 'provider' => null],
        'reply' => ['comment' => 'Thank you', 'state' => 'REJECTED', 'violation' => 'PII'],
        'acknowledged' => false,
        'needsReply' => false,
        'canReply' => false,
        'assignment' => ['assignee' => null, 'assigneeId' => null, 'approver' => null, 'approverId' => null],
    ])->and(Values::arr($rows[1])['reviewer'])->toBeNull()
        ->and(Values::arr($rows[1])['comment'])->toBeNull()
        ->and(Values::arr($rows[1])['providerTitle'])->toBeNull()
        ->and(Values::arr($rows[1])['reply'])->toBeNull()
        ->and(Values::arr($rows[1])['needsReply'])->toBeTrue();
});

test('the list is newest first and paged', function (): void {
    foreach (range(1, 26) as $day) {
        onPage(sprintf('r%02d', $day), ['createdAt' => new DateTimeImmutable(sprintf('2026-01-%02d', $day))]);
    }

    reviewer(PAGE_READER);
    $first = Values::arr(reviewsProps()['list']);

    expect(listed()[0])->toBe('r26')
        ->and(listed())->toHaveCount(25)
        ->and([$first['total'], $first['page'], $first['pages']])->toBe([26, 1, 2])
        ->and(listed('page=2'))->toBe(['r01'])
        ->and(listed('page=-3')[0])->toBe('r26');
});

test('each filter narrows the list', function (string $query, array $expected): void {
    onPage('plain');
    onPage('east-five', ['locationEntryId' => 'east', 'rating' => 5, 'createdAt' => new DateTimeImmutable('2026-03-03 23:59:59 UTC')]);
    onPage('ann', ['providerEntryId' => 'ann', 'createdAt' => new DateTimeImmutable('2026-03-05 00:00:00 UTC')]);
    onPage('pending', ['replyComment' => 'Thanks', 'replyState' => 'PENDING', 'replyUpdatedAt' => new DateTimeImmutable('2026-03-02'), 'createdAt' => new DateTimeImmutable('2026-02-01')]);
    onPage('rejected', ['replyComment' => 'Thanks', 'replyState' => 'REJECTED', 'replyUpdatedAt' => new DateTimeImmutable('2026-03-02'), 'createdAt' => new DateTimeImmutable('2026-01-01')]);

    $store = app(ReviewStore::class);
    $now = new DateTimeImmutable('2026-03-20');
    // Flagged although it has a reply, cleared although it has none, and looked at only
    $store->saveState('locations/2', 'pending', $store->state('locations/2', 'pending')->flag(true, 'x', $now));
    $store->saveState('locations/2', 'plain', $store->state('locations/2', 'plain')->flag(false, 'x', $now));
    $store->saveState('locations/2', 'ann', $store->state('locations/2', 'ann')->acknowledge('x', $now));
    reviewer(PAGE_READER);

    expect(listed($query))->toBe($expected);
})->with([
    'none set' => ['', ['ann', 'east-five', 'plain', 'pending', 'rejected']],
    'location' => ['location=east', ['east-five']],
    'provider' => ['provider=ann', ['ann']],
    'rating' => ['rating=5', ['east-five']],
    'no such rating' => ['rating=9', ['ann', 'east-five', 'plain', 'pending', 'rejected']],
    'no reply' => ['reply=none', ['ann', 'east-five', 'plain']],
    'replied' => ['reply=replied', ['pending', 'rejected']],
    'reply waiting' => ['reply=pending', ['pending']],
    'reply rejected' => ['reply=rejected', ['rejected']],
    'from' => ['from=2026-03-03', ['ann', 'east-five']],
    'to takes the whole day' => ['to=2026-03-03', ['east-five', 'plain', 'pending', 'rejected']],
    'no such day' => ['to=2026-02-31', ['ann', 'east-five', 'plain', 'pending', 'rejected']],
    'acknowledged' => ['acknowledged=yes', ['ann', 'plain', 'pending']],
    'not acknowledged' => ['acknowledged=no', ['east-five', 'rejected']],
    'needs a reply' => ['needs_reply=yes', ['ann', 'east-five', 'pending']],
    'needs none' => ['needs_reply=no', ['plain', 'rejected']],
]);

test('a page past the end is the last one', function (): void {
    foreach (range(1, 26) as $number) {
        onPage('p'.$number);
    }

    reviewer(PAGE_READER);
    $list = Values::arr(reviewsProps('page=9')['list'] ?? null);

    expect($list['page'])->toBe(2)
        ->and($list['pages'])->toBe(2)
        ->and($list['rows'])->toHaveCount(1);
});

test('a page before the first is the first, whatever the request says', function (): void {
    foreach (range(1, 26) as $number) {
        onPage('p'.$number);
    }

    $user = reviewer(PAGE_READER);
    request()->merge(['page' => 2]);

    expect(app(ReviewList::class)->page($user, ReviewFilters::fromRequest(request()), 0)['page'])->toBe(1);
});

test('a rating from one to five is a filter and no other is', function (string $asked, string $held): void {
    expect(ReviewFilters::fromRequest(Request::create('/', 'GET', ['rating' => $asked]))->toArray()['rating'])->toBe($held);
})->with([['0', ''], ['1', '1'], ['5', '5'], ['6', '']]);

test('the filter choices are ordered by title and then id, and a row shows the titles', function (): void {
    foreach (['a', 'd', 'c', 'b'] as $number => $id) {
        onPage('r'.$number, ['locationEntryId' => $id, 'providerEntryId' => $id, 'createdAt' => new DateTimeImmutable('2026-03-0'.($number + 1))]);
    }

    titled(['a' => 'Zed', 'b' => 'Same', 'c' => 'Alpha', 'd' => 'Same']);
    $user = reviewer(PAGE_READER);
    $list = app(ReviewList::class);
    $ordered = [['value' => 'c', 'label' => 'Alpha'], ['value' => 'b', 'label' => 'Same'], ['value' => 'd', 'label' => 'Same'], ['value' => 'a', 'label' => 'Zed']];

    expect($list->options($user))->toBe(['locations' => $ordered, 'providers' => $ordered]);

    $row = $list->page($user, ReviewFilters::fromRequest(Request::create('/')), 1)['rows'][0];

    expect([$row['locationTitle'], $row['providerTitle']])->toBe(['Same', 'Same']);
});

test('a review purged while the page is read is left out, and the rest are listed', function (): void {
    onPage('r1', ['createdAt' => new DateTimeImmutable('2026-03-03')]);
    onPage('r2', ['createdAt' => new DateTimeImmutable('2026-03-02')]);
    onPage('r3', ['createdAt' => new DateTimeImmutable('2026-03-01')]);
    $user = reviewer(PAGE_READER);

    $real = app(ReviewStore::class);
    $store = Mockery::mock(ReviewStore::class);
    $store->shouldReceive('find')->andReturnUsing(static fn (string $location, string $id): ?StoredReview => $id === 'r2' ? null : $real->find($location, $id));
    $store->shouldReceive('state')->andReturnUsing($real->state(...));
    app()->instance(ReviewStore::class, $store);

    $rows = app(ReviewList::class)->page($user, ReviewFilters::fromRequest(Request::create('/')), 1)['rows'];

    expect(array_column($rows, 'reviewId'))->toBe(['r1', 'r3']);
});

test('an acknowledged review says so', function (): void {
    onPage('r1');
    reviewer(PAGE_WORKER);
    expectToasts('Review marked as acknowledged.');
    act('acknowledge');

    expect(Values::arr(Values::arr(reviewsProps()['list'])['rows'])[0])->toMatchArray(['acknowledged' => true]);
});

test('a flag needs a yes or a no, and says which was recorded', function (): void {
    onPage('r1');
    reviewer(PAGE_WORKER);

    act('flag')->assertSessionHasErrors('needs_reply');
    act('flag', ['needs_reply' => 'maybe'])->assertSessionHasErrors('needs_reply');

    expectToasts('Review marked as not needing a reply.');
    act('flag', ['needs_reply' => false])->assertSessionHasNoErrors();
});

test('the controller refuses when no user is signed in, whatever the route lets through', function (string $action): void {
    $status = null;

    try {
        app()->call(ReviewsController::class.'@'.$action);
    } catch (HttpException $httpException) {
        $status = $httpException->getStatusCode();
    }

    expect($status)->toBe(403);
})->with(['index', 'acknowledge']);

test('the page holds the filters it was asked for', function (): void {
    reviewer(PAGE_READER);

    expect(reviewsProps('location=a&provider=b&rating=2&reply=none&from=2026-03-01&to=2026-03-02&acknowledged=yes&needs_reply=no')['filters'])->toBe([
        'location' => 'a', 'provider' => 'b', 'rating' => '2', 'reply' => 'none', 'from' => '2026-03-01', 'to' => '2026-03-02', 'acknowledged' => 'yes', 'needs_reply' => 'no', 'queue' => '', 'waiting' => '', 'approver' => '',
    ])->and(Values::arr(reviewsProps('queue=approval&waiting=3&approver=me')['filters']))->toMatchArray(['queue' => 'approval', 'waiting' => '3', 'approver' => 'me'])
        ->and(reviewsProps('rating=0&reply=all&acknowledged=maybe')['filters'])->toBe([
            'location' => '', 'provider' => '', 'rating' => '', 'reply' => '', 'from' => '', 'to' => '', 'acknowledged' => '', 'needs_reply' => '', 'queue' => '', 'waiting' => '', 'approver' => '',
        ]);
});

test('the page carries the guardrail, the byte limit and where each action goes', function (): void {
    reviewer(PAGE_READER);
    $props = reviewsProps();

    expect(Values::arr($props['guardrail'])['warning'])->toStartWith('A reply is public.')
        ->and(array_keys(Values::arr(Values::arr($props['guardrail'])['checklist'])))->toBe(['no_patient', 'no_health_information'])
        ->and($props['maxBytes'])->toBe(4096)
        ->and($props['url'])->toBe(cp_route('listings-management.reviews'))
        ->and($props['replyUrl'])->toBe(cp_route('listings-management.reviews.reply'))
        ->and($props['deleteUrl'])->toBe(cp_route('listings-management.reviews.delete-reply'))
        ->and($props['acknowledgeUrl'])->toBe(cp_route('listings-management.reviews.acknowledge'))
        ->and($props['flagUrl'])->toBe(cp_route('listings-management.reviews.flag'));
});

test('the checklist is complete whatever else is sent with it', function (): void {
    expect(app(ReplyGuardrail::class)->isComplete([['nested'], 'no_patient', 'no_health_information']))->toBeTrue();
});

test('a reply can wait only on a connection that stores jobs', function (string $default, mixed $connection, bool $waits): void {
    config()->set('queue.default', $default);
    config()->set('aether-listings-management.reviews.queue.connection', $connection);

    expect(RetryReviewReply::canWait())->toBe($waits);
})->with([
    'the default stores' => ['database', null, true],
    'the default runs at once' => ['sync', null, false],
    'a named one that stores' => ['sync', 'database', true],
    'a named one that runs at once' => ['database', 'sync', false],
    'an empty name' => ['database', '', true],
    'not a name' => ['database', ['sync'], true],
]);

test('a confirmed reply is sent, stored and recorded without its text', function (): void {
    onPage('r1');
    $transport = googleAnswers();
    reviewer(PAGE_REPLIER, ['west']);
    expectToasts('Google took the reply.');

    act('reply', CONFIRMED_REPLY)->assertRedirect()->assertSessionHasNoErrors();

    $record = ReplyAcknowledgementRecord::query()->sole()->getAttributes();

    expect(written($transport))->toHaveCount(1)
        ->and(written($transport)[0])->toStartWith('PUT ')->toContain('accounts/1/locations/2/reviews/r1/reply')
        ->and(app(ReviewStore::class)->find('locations/2', 'r1')?->replyComment)->toBe('Thank you')
        ->and($record['location'])->toBe('locations/2')
        ->and($record['review_id'])->toBe('r1')
        ->and($record['acknowledged_by'])->toBe('reviewer')
        ->and($record['acknowledged_at'])->toStartWith('2026-03-21 09:00:00')
        ->and($record['reply_hash'])->toBe(hash('sha256', 'Thank you'))
        ->and($record['checklist_hash'])->toBe(hash('sha256', implode("\n", app(ReplyGuardrail::class)->checklist())))
        ->and(implode(' ', array_map(Values::str(...), $record)))->not->toContain('Thank you');
});

test('a reply without the whole checklist is refused and nothing is sent', function (array $data): void {
    onPage('r1');
    $transport = googleAnswers();
    reviewer(PAGE_REPLIER);

    act('reply', $data)->assertSessionHasErrors(['checklist' => 'Confirm every statement in the checklist before sending.']);

    expect(written($transport))->toBe([])
        ->and(ReplyAcknowledgementRecord::query()->count())->toBe(0);
})->with([
    'none' => [['comment' => 'Thank you']],
    'one of two' => [['comment' => 'Thank you', 'checklist' => ['no_patient']]],
    'not a list' => [['comment' => 'Thank you', 'checklist' => 'no_patient']],
]);

test('a reply Google does not take says why', function (): void {
    onPage('r1');
    googleAnswers();
    reviewer(PAGE_REPLIER);

    act('reply', ['comment' => '  '] + CONFIRMED_REPLY)->assertSessionHasErrors(['reply' => 'The reply has no text.']);
});

test('a reply Google takes and then rejects is shown as a problem, not a success', function (): void {
    onPage('r1');
    googleAnswers(new HttpResponse(200, json_encode(['comment' => 'Thank you.', 'reviewReplyState' => 'REJECTED'], JSON_THROW_ON_ERROR)));
    reviewer(PAGE_REPLIER);
    $toast = Toast::spy();
    $toast->shouldReceive('toArray')->andReturn([]);

    act('reply', ['comment' => 'Thank you.', 'checklist' => ['no_patient', 'no_health_information']])
        ->assertSessionHasErrors('reply');

    $toast->shouldNotHaveReceived('success');
});

test('a reply to a listing with no known account is not sent', function (): void {
    onPage('r1', ['location' => 'locations/7']);
    reviewer(PAGE_REPLIER);

    act('reply', ['location' => 'locations/7'] + CONFIRMED_REPLY)->assertSessionHasErrors('reply');

    expect(ReplyAcknowledgementRecord::query()->count())->toBe(0);
});

test('the sweep account is used before the import account', function (): void {
    ReviewImportRecord::query()->create(['account' => 'accounts/1', 'listing' => 'locations/2', 'location_entry_id' => 'west', 'status' => 'done']);

    expect(app(ListingAccounts::class)->of('locations/2'))->toBe('accounts/1')
        ->and(app(ListingAccounts::class)->of('locations/7'))->toBeNull();

    ReviewSweepRecord::query()->create(['account' => 'accounts/5', 'listing' => 'locations/2', 'location_entry_id' => 'west']);

    expect(app(ListingAccounts::class)->of('locations/2'))->toBe('accounts/5');
});

test('a reply is deleted at Google and cleared here', function (): void {
    onPage('r1', ['replyComment' => 'Thank you', 'replyUpdatedAt' => new DateTimeImmutable('2026-03-02')]);
    $transport = googleAnswers();
    reviewer(PAGE_REPLIER);
    expectToasts('Google deleted the reply.');

    act('delete-reply')->assertRedirect()->assertSessionHasNoErrors();

    expect(written($transport))->toHaveCount(1)
        ->and(written($transport)[0])->toStartWith('DELETE ')
        ->and(app(ReviewStore::class)->find('locations/2', 'r1')?->replyComment)->toBeNull();
});

test('acknowledging and flagging are recorded against the user', function (): void {
    onPage('r1');
    reviewer(PAGE_WORKER);
    expectToasts('Review marked as acknowledged.', 'Review marked as not needing a reply.', 'Review flagged as needing a reply.');
    $state = static fn () => app(ReviewStore::class)->state('locations/2', 'r1');

    act('acknowledge')->assertRedirect();

    expect($state()->acknowledgedBy)->toBe('reviewer')->and($state()->needsReply)->toBeNull();

    act('flag', ['needs_reply' => false])->assertRedirect();

    expect($state()->needsReply)->toBeFalse()->and($state()->needsReplySetBy)->toBe('reviewer');

    act('flag', ['needs_reply' => true])->assertRedirect();

    expect($state()->needsReply)->toBeTrue();

    act('flag', ['needs_reply' => 'perhaps'])->assertSessionHasErrors('needs_reply');
});

test('the page is routed behind the permission, and listed in the navigation behind it', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.listings-management.reviews');

    expect($route?->getActionName())->toBe(ReviewsController::class.'@index')
        ->and($route?->gatherMiddleware())->toContain('can:view reviews');

    Nav::swap($nav = new Navigation);
    new ServiceProvider(app())->bootAddon();
    $registered = static fn (string $property): array => Values::arr(new ReflectionProperty($nav, $property)->getValue($nav));

    foreach ($registered('extensions') as $extend) {
        if ($extend instanceof Closure) {
            $extend($nav);
        }
    }

    $listed = [];

    foreach ($registered('items') as $item) {
        if ($item instanceof NavItem && $item->display() === 'Listing reviews') {
            $listed[] = [$item->section(), $item->url(), $item->icon(), data_get($item->authorization(), 'ability')];
        }
    }

    expect($listed)->toBe([['Tools', Values::str(cp_route('listings-management.reviews')), 'mail', 'view reviews']]);
});

const APPROVER = ['view reviews', 'approve review replies'];

/**
 * Both statements ticked, for a step that names the version of the reply shown.
 *
 * @return array{version: int, checklist: list<string>}
 */
function step(int $version): array
{
    return ['version' => $version, 'checklist' => ['no_patient', 'no_health_information']];
}

/** Turn the approval path on. */
function approvalOn(): void
{
    config()->set('aether-listings-management.reviews.approval', true);
}

/**
 * @phpstan-assert StoredReview $review
 */
function assert_stored(?StoredReview $review): void
{
    if (! $review instanceof StoredReview) {
        throw new RuntimeException('Store the review `r1` before writing a reply to it.');
    }
}

/**
 * A reply to `r1` that another user wrote, taken as far as this state.
 */
function written_by_another(ReplyState $state = ReplyState::Submitted): void
{
    $approval = new ReplyApproval;
    $review = app(ReviewStore::class)->find('locations/2', 'r1');

    assert_stored($review);

    $approval->save($review, 'Thank you', 0, 'writer');

    if ($state !== ReplyState::Draft) {
        $approval->submit($review, 1, 'writer', new DateTimeImmutable('2026-03-20'));
    }

    if ($state === ReplyState::Approved) {
        $approval->approve($review, 2, 'other', new DateTimeImmutable('2026-03-20'));
    }
}

function held(): ?ReplyState
{
    return new ReplyApproval()->find('locations/2', 'r1')?->state;
}

test('with approval off the steps of the path are not there', function (string $action): void {
    onPage('r1');
    $transport = googleAnswers();
    reviewer([...PAGE_WORKER, 'approve review replies']);

    test()->postJson(Values::str(cp_route('listings-management.reviews.'.$action)), ['location' => 'locations/2', 'review' => 'r1', 'comment' => 'Thank you', ...step(1)])->assertNotFound();

    expect(held())->toBeNull()->and(written($transport))->toBe([]);
})->with(['draft', 'submit', 'approve', 'reject', 'send']);

test('with approval on a reply cannot be sent in one step', function (): void {
    approvalOn();
    onPage('r1');
    $transport = googleAnswers();
    reviewer(PAGE_WORKER);

    refused('reply', CONFIRMED_REPLY);

    expect(written($transport))->toBe([]);
});

test('with approval on the reply service sends no reply that is not approved', function (ReplyState $state): void {
    approvalOn();
    onPage('r1');
    $transport = googleAnswers();
    written_by_another($state);

    $result = app(ReviewReplies::class)->post('accounts/1/locations/2/reviews/r1', 'Thank you');

    expect($result->status)->toBe(ReplyStatus::Blocked)->and(written($transport))->toBe([]);
})->with([ReplyState::Draft, ReplyState::Submitted]);

test('with approval on the reply service sends only the approved text, to the review as it was', function (): void {
    approvalOn();
    onPage('r1');
    $transport = googleAnswers();
    written_by_another(ReplyState::Approved);
    $replies = app(ReviewReplies::class);

    expect($replies->post('accounts/1/locations/2/reviews/r1', 'Other words')->status)->toBe(ReplyStatus::Blocked);

    onPage('r1', ['comment' => 'Rude staff', 'updatedAt' => new DateTimeImmutable('2026-03-02 12:00:00 UTC')]);

    expect($replies->post('accounts/1/locations/2/reviews/r1', 'Thank you')->message)->toContain('The review changed')
        ->and(written($transport))->toBe([]);
});

test('a reply goes from draft to posted, one permitted step at a time', function (): void {
    approvalOn();
    onPage('r1');
    $transport = googleAnswers();
    expectToasts('Draft saved.', 'Reply submitted for approval.');
    reviewer(['view reviews', 'create review replies']);

    act('draft', ['comment' => 'Thank you'])->assertSessionHasNoErrors();
    act('submit', step(1))->assertSessionHasNoErrors();

    expect(held())->toBe(ReplyState::Submitted)->and(ReplyAcknowledgementRecord::query()->count())->toBe(1);
    refused('approve', step(2));
    refused('send', step(2));
    expect(written($transport))->toBe([]);
});

test("an approver approves another writer's reply, and a sender posts it", function (): void {
    approvalOn();
    onPage('r1');
    $transport = googleAnswers();
    written_by_another();
    expectToasts('Reply approved.', 'Google took the reply.');
    reviewer([...APPROVER, 'send review replies']);

    act('send', step(2))->assertSessionHasErrors('reply');
    act('approve', step(2))->assertSessionHasNoErrors();

    expect(written($transport))->toBe([]);

    act('send', step(3))->assertSessionHasNoErrors();

    expect(written($transport))->toHaveCount(1)
        ->and(held())->toBe(ReplyState::Posted)
        ->and(ReplyAcknowledgementRecord::query()->count())->toBe(2);
});

test('nobody approves a reply they wrote any of, a super user included', function (bool $super): void {
    approvalOn();
    onPage('r1');
    written_by_another(ReplyState::Draft);
    expectToasts('Draft saved.', 'Reply submitted for approval.');
    $user = reviewer([...PAGE_REPLIER, 'approve review replies']);

    if ($super) {
        $user->makeSuper();
    }

    act('draft', ['comment' => 'Thank you kindly', 'version' => 1])->assertSessionHasNoErrors();
    act('submit', step(2))->assertSessionHasNoErrors();
    act('approve', step(3))->assertSessionHasErrors('reply');

    expect(held())->toBe(ReplyState::Submitted)->and(ReplyAcknowledgementRecord::query()->count())->toBe(1);
})->with(['a role holding both' => [false], 'a super user' => [true]]);

test('approval takes the checklist and the version that was shown', function (array $data, string $error): void {
    approvalOn();
    onPage('r1');
    written_by_another();
    reviewer(APPROVER);

    act('approve', $data)->assertSessionHasErrors($error);

    expect(held())->toBe(ReplyState::Submitted);
})->with([
    'no checklist' => [['version' => 2], 'checklist'],
    'an earlier version' => [step(1), 'reply'],
]);

test('a returned reply is edited and submitted again', function (): void {
    approvalOn();
    onPage('r1');
    written_by_another();
    expectToasts('Reply returned to draft.', 'Draft saved.', 'Reply submitted for approval.');
    reviewer([...PAGE_REPLIER, 'approve review replies']);

    act('reject', ['version' => 2])->assertSessionHasNoErrors();
    expect(held())->toBe(ReplyState::Draft);

    act('draft', ['comment' => 'Thank you again', 'version' => 3])->assertSessionHasNoErrors();
    act('submit', step(4))->assertSessionHasNoErrors();

    expect(held())->toBe(ReplyState::Submitted);
});

test('each step is refused for a user lacking its permission', function (string $action, array $permissions): void {
    approvalOn();
    onPage('r1');
    written_by_another($action === 'send' ? ReplyState::Approved : ReplyState::Submitted);
    $before = held();
    $transport = googleAnswers();
    reviewer(['view reviews', ...$permissions]);

    refused($action, ['comment' => 'Changed', ...step($action === 'send' ? 3 : 2)]);

    expect(held())->toBe($before)->and(written($transport))->toBe([]);
})->with([
    'draft' => ['draft', ['send review replies', 'approve review replies']],
    'submit' => ['submit', ['send review replies', 'approve review replies']],
    'approve' => ['approve', ['create review replies', 'send review replies']],
    'reject' => ['reject', ['create review replies', 'send review replies']],
    'send' => ['send', ['create review replies', 'approve review replies']],
]);

test('each step is refused outside the scope', function (string $action): void {
    approvalOn();
    onPage('r1', ['locationEntryId' => 'east']);
    written_by_another($action === 'send' ? ReplyState::Approved : ReplyState::Submitted);
    $before = held();
    $transport = googleAnswers();
    reviewer([...PAGE_REPLIER, 'approve review replies'], ['west']);

    refused($action, ['comment' => 'Changed', ...step($action === 'send' ? 3 : 2)]);

    expect(held())->toBe($before)->and(written($transport))->toBe([]);
})->with(['draft', 'submit', 'approve', 'reject', 'send']);

test('the page shows no unsent reply to a person who only reads', function (): void {
    approvalOn();
    onPage('r1');
    written_by_another();
    reviewer(PAGE_READER);

    expect(Values::arr(Values::arr(Values::arr(reviewsProps()['list'])['rows'])[0]))->not->toHaveKey('draft');
});

test('the page shows an unsent reply to those who work on replies', function (): void {
    approvalOn();
    onPage('r1');
    written_by_another();
    reviewer(APPROVER);

    $draft = Values::arr(Values::arr(Values::arr(Values::arr(reviewsProps()['list'])['rows'])[0])['draft']);

    expect($draft)->toMatchArray(['state' => 'submitted', 'comment' => 'Thank you', 'version' => 2, 'mine' => false, 'stale' => false, 'submittedAt' => '2026-03-20']);
});

test('an edit made from an earlier version of the draft is refused', function (): void {
    approvalOn();
    onPage('r1');
    written_by_another(ReplyState::Approved);
    reviewer(PAGE_REPLIER);

    act('draft', ['comment' => 'Stale words', 'version' => 1])->assertSessionHasErrors('reply');

    expect(held())->toBe(ReplyState::Approved);
});

test('the writers of a posted reply cannot approve an edit of it', function (): void {
    approvalOn();
    onPage('r1');
    written_by_another(ReplyState::Approved);
    new ReplyApproval()->posted('locations/2', 'r1', 'Thank you');
    onPage('r1', ['replyComment' => 'Thank you', 'replyUpdatedAt' => new DateTimeImmutable('2026-03-20')]);
    $review = app(ReviewStore::class)->find('locations/2', 'r1');
    assert_stored($review);

    new ReplyApproval()->save($review, 'Thank you!', 0, 'editor');

    expect(new ReplyApproval()->find('locations/2', 'r1')?->authors)->toBe(['writer', 'editor']);
});

test('an approval lapses when a reply reaches the review another way', function (): void {
    approvalOn();
    onPage('r1');
    $transport = googleAnswers();
    written_by_another(ReplyState::Approved);
    onPage('r1', ['replyComment' => 'Sent with approval off', 'replyUpdatedAt' => new DateTimeImmutable('2026-03-20')]);

    expect(app(ReviewReplies::class)->post('accounts/1/locations/2/reviews/r1', 'Thank you')->status)->toBe(ReplyStatus::Blocked)
        ->and(written($transport))->toBe([]);
});

test('a reply being sent cannot be returned to draft', function (): void {
    approvalOn();
    onPage('r1');
    written_by_another(ReplyState::Approved);
    $review = app(ReviewStore::class)->find('locations/2', 'r1');
    assert_stored($review);

    $why = new ReplyApproval()->exclusive('locations/2', 'r1', static fn (): ?string => new ReplyApproval(0)->reject($review, 3, 'other'));

    expect($why)->toContain('Another change')->and(held())->toBe(ReplyState::Approved);
});

test('a site without the drafts table still purges its stored reviews', function (): void {
    onPage('r1');
    Schema::drop('listings_reply_drafts');

    app(ReviewStore::class)->delete('locations/2', 'r1');

    expect(app(ReviewStore::class)->find('locations/2', 'r1'))->toBeNull();
});

test('an unsent reply is deleted with its review', function (): void {
    onPage('r1');
    written_by_another();

    app(ReviewStore::class)->delete('locations/2', 'r1');

    expect(held())->toBeNull();
});

/**
 * Store the review a reply is written for, and hand it back.
 */
function stored_review(string $id = 'r1'): StoredReview
{
    $review = app(ReviewStore::class)->find('locations/2', $id);

    assert_stored($review);

    return $review;
}

/**
 * A draft row written past the approval path, for another review or in a shape the path does not write.
 *
 * @param  array<string, mixed>  $with
 */
function draft_row(array $with): void
{
    ReplyDraftRecord::query()->create([
        'location' => 'locations/2',
        'review_id' => 'r1',
        'comment' => 'Thank you',
        'state' => 'approved',
        'authors' => '["writer"]',
        'written_by' => 'writer',
        'review_hash' => 'none',
        'version' => 3,
        ...$with,
    ]);
}

/**
 * @return list<string> The state and version of every draft row, in the order written.
 */
function draft_states(): array
{
    $states = [];

    foreach (ReplyDraftRecord::query()->orderBy('id')->get() as $row) {
        $states[] = Values::str($row->getAttributes()['state']).' '.Values::str($row->getAttributes()['location']).' '.json_encode($row->getAttributes()['version']);
    }

    return $states;
}

test('a held reply reads back with who took it where, and when', function (): void {
    onPage('r1');
    written_by_another(ReplyState::Draft);
    $approval = new ReplyApproval;

    expect($approval->find('locations/2', 'r1'))->toMatchObject(['writtenBy' => 'writer', 'submittedBy' => null, 'submittedAt' => null, 'approvedBy' => null, 'approvedAt' => null, 'version' => 1]);

    $approval->submit(stored_review(), 1, 'asker', new DateTimeImmutable('2026-03-20 10:00:00 UTC'));
    $approval->approve(stored_review(), 2, 'other', new DateTimeImmutable('2026-03-21 11:00:00 UTC'));

    $held = $approval->find('locations/2', 'r1');

    expect($held)->toMatchObject(['submittedBy' => 'asker', 'approvedBy' => 'other', 'version' => 3])
        ->and($held?->submittedAt?->format('Y-m-d H:i'))->toBe('2026-03-20 10:00')
        ->and($held?->approvedAt?->format('Y-m-d H:i'))->toBe('2026-03-21 11:00');
});

test('a held reply is the one for that listing and that review', function (): void {
    draft_row(['location' => 'locations/1', 'comment' => 'Another listing']);
    draft_row(['review_id' => 'r2', 'comment' => 'Another review']);
    draft_row(['comment' => 'This one']);

    expect(new ReplyApproval()->find('locations/2', 'r1')?->comment)->toBe('This one');
});

test('a held reply whose authors and version are not as written is read for what holds', function (): void {
    draft_row(['authors' => '{"first":"writer","second":5}', 'version' => 'not a number']);

    expect(new ReplyApproval()->find('locations/2', 'r1'))->toMatchObject(['authors' => ['writer'], 'version' => 0]);

    ReplyDraftRecord::query()->update(['version' => 1.5]);

    expect(new ReplyApproval()->find('locations/2', 'r1')?->version)->toBe(1);
});

test('a reply of nothing but space is not saved, and one at the limit is', function (): void {
    onPage('r1');
    $approval = new ReplyApproval;

    expect($approval->save(stored_review(), "  \n ", 0, 'writer'))->toBe('The reply has no text.')
        ->and($approval->save(stored_review(), str_repeat('a', ReviewReplies::MAX_BYTES), 0, 'writer'))->toBeNull();
});

test('text saved unchanged changes nothing, until the review it answers changes', function (): void {
    onPage('r1');
    written_by_another(ReplyState::Approved);
    $approval = new ReplyApproval;

    expect($approval->save(stored_review(), 'Thank you', 3, 'writer'))->toBeNull()
        ->and(draft_states())->toBe(['approved locations/2 3']);

    onPage('r1', ['rating' => 1, 'updatedAt' => new DateTimeImmutable('2026-03-02 12:00:00 UTC')]);

    expect($approval->save(stored_review(), 'Thank you', 3, 'writer'))->toBeNull()
        ->and(draft_states())->toBe(['draft locations/2 4']);
});

test('an edit keeps the earlier writers once each, and takes the reply off every step', function (): void {
    onPage('r1');
    written_by_another(ReplyState::Approved);
    ReplyDraftRecord::query()->update(['authors' => '["writer","writer"]']);

    new ReplyApproval()->save(stored_review(), 'Thank you so much', 3, 'editor');

    expect(ReplyDraftRecord::query()->value('authors'))->toBe('["writer","editor"]')
        ->and(new ReplyApproval()->find('locations/2', 'r1'))->toMatchObject(['submittedBy' => null, 'submittedAt' => null, 'approvedBy' => null, 'approvedAt' => null]);
});

test('a step on a review with no reply is refused', function (): void {
    onPage('r1');
    $approval = new ReplyApproval;
    $now = new DateTimeImmutable('2026-03-20');

    expect($approval->submit(stored_review(), 1, 'writer', $now))->toBe(ReplyApproval::CHANGED)
        ->and($approval->approve(stored_review(), 1, 'other', $now))->toBe(ReplyApproval::CHANGED)
        ->and($approval->unapproved(stored_review(), 'Thank you'))->toContain('need approval')
        ->and($approval->unapproved(null, 'Thank you'))->toContain('need approval');

    $approval->posted('locations/2', 'r1', 'Thank you');

    expect(draft_states())->toBe([]);
});

test('a draft written for other wording is not submitted', function (): void {
    onPage('r1');
    written_by_another(ReplyState::Draft);
    onPage('r1', ['rating' => 1, 'updatedAt' => new DateTimeImmutable('2026-03-02 12:00:00 UTC')]);

    expect(new ReplyApproval()->submit(stored_review(), 1, 'writer', new DateTimeImmutable('2026-03-20')))->toContain('The review changed');
});

test('a submitted or an approved reply is returned to draft with no step left on it', function (ReplyState $state, int $version): void {
    onPage('r1');
    written_by_another($state);
    $approval = new ReplyApproval;

    expect($approval->reject(stored_review(), $version, 'other'))->toBeNull()
        ->and($approval->find('locations/2', 'r1'))->toMatchObject(['state' => ReplyState::Draft, 'submittedBy' => null, 'submittedAt' => null, 'approvedBy' => null, 'approvedAt' => null]);
})->with([[ReplyState::Submitted, 2], [ReplyState::Approved, 3]]);

test('a step changes the reply of its own review and no other', function (): void {
    onPage('r1');
    draft_row(['location' => 'locations/1']);
    draft_row(['review_id' => 'r2']);
    draft_row([]);

    expect(new ReplyApproval()->reject(stored_review(), 3, 'other'))->toBeNull()
        ->and(draft_states())->toBe(['approved locations/1 3', 'approved locations/2 3', 'draft locations/2 4']);
});

test('a send is recorded on the approved reply of its own review, with the text that went', function (): void {
    draft_row(['location' => 'locations/1']);
    draft_row(['review_id' => 'r2']);
    draft_row([]);
    $approval = new ReplyApproval;

    $approval->posted('locations/2', 'r1', 'Other words');

    expect(draft_states())->toBe(['approved locations/1 3', 'approved locations/2 3', 'approved locations/2 3']);

    $approval->posted('locations/2', 'r1', 'Thank you');

    expect(draft_states())->toBe(['approved locations/1 3', 'approved locations/2 3', 'posted locations/2 4']);
});

test('a reply that is not approved is left as it is by a send of its text', function (): void {
    draft_row(['state' => 'draft']);

    new ReplyApproval()->posted('locations/2', 'r1', 'Thank you');

    expect(draft_states())->toBe(['draft locations/2 3']);
});

test('a reply changed while its send was being recorded stays as it is', function (): void {
    draft_row([]);
    ReplyDraftRecord::retrieved(static function (): void {
        ReplyDraftRecord::query()->update(['version' => 9]);
    });

    new ReplyApproval()->posted('locations/2', 'r1', 'Thank you');

    expect(draft_states())->toBe(['approved locations/2 9']);
});

test('a change waits on the lock of its own review', function (): void {
    onPage('r1');
    written_by_another();
    $lock = Cache::lock('aether-listings-management:reply-approval:locations/2:r1', 30);

    expect($lock->get())->toBeTrue()
        ->and(new ReplyApproval(0)->reject(stored_review(), 2, 'other'))->toContain('Another change');

    $lock->release();

    expect(new ReplyApproval(0)->reject(stored_review(), 2, 'other'))->toBeNull();
});

test('an approved reply is not sent while a change holds it', function (): void {
    approvalOn();
    onPage('r1');
    $transport = googleAnswers();
    written_by_another(ReplyState::Approved);
    app()->instance(ReplyApproval::class, new ReplyApproval(0));

    new ReplyApproval()->exclusive('locations/2', 'r1', static fn (): mixed => app(ReviewReplies::class)->post('accounts/1/locations/2/reviews/r1', 'Thank you'));

    expect(written($transport))->toBe([]);
});

test('the page is given the steps only where replies take approval', function (): void {
    onPage('r1');
    reviewer(PAGE_REPLIER);
    $off = reviewsProps();

    expect($off['approval'])->toBeFalse()
        ->and($off['can'])->toBe(['reply' => true, 'acknowledge' => false, 'flag' => false])
        ->and(Values::arr(Values::arr(Values::arr($off['list'])['rows'])[0]))->not->toHaveKey('draft');

    approvalOn();
    $on = reviewsProps();

    expect($on['can'])->toBe(['reply' => true, 'acknowledge' => false, 'flag' => false, 'draft' => true, 'approve' => false, 'send' => true])
        ->and($on)->toMatchArray([
            'approval' => true,
            'draftUrl' => Values::str(cp_route('listings-management.reviews.draft')),
            'submitUrl' => Values::str(cp_route('listings-management.reviews.submit')),
            'approveUrl' => Values::str(cp_route('listings-management.reviews.approve')),
            'rejectUrl' => Values::str(cp_route('listings-management.reviews.reject')),
            'sendUrl' => Values::str(cp_route('listings-management.reviews.send')),
        ])
        ->and(Values::arr(Values::arr(Values::arr($on['list'])['rows'])[0]))->toMatchArray(['reviewId' => 'r1', 'draft' => null]);
});

test('an approver is told the approve step is theirs', function (): void {
    approvalOn();
    onPage('r1');
    reviewer(APPROVER);

    expect(reviewsProps()['can'])->toBe(['reply' => false, 'acknowledge' => false, 'flag' => false, 'draft' => false, 'approve' => true, 'send' => false]);
});

/**
 * @return mixed The unsent reply of the first row the page shows.
 */
function shown_draft(): mixed
{
    return Values::arr(Values::arr(Values::arr(reviewsProps()['list'])['rows'])[0])['draft'];
}

test('the page names who took an unsent reply where it is', function (): void {
    approvalOn();
    onPage('r1');
    written_by_another(ReplyState::Draft);
    $writer = User::make();
    if (! $writer instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its users in files.');
    }

    $writer->set('name', 'Wanda Writer');
    reviewer(APPROVER);
    // Only the look-up by id is replaced; the rest of the users stay as they are
    $users = Mockery::mock(User::getFacadeRoot())->makePartial();
    $users->shouldReceive('find')->with('writer')->andReturn($writer);
    $users->shouldReceive('find')->with('other')->andReturn(null);
    User::swap($users);

    expect(shown_draft())->toBe(['state' => 'draft', 'comment' => 'Thank you', 'version' => 1, 'writtenBy' => 'Wanda Writer', 'submittedBy' => null, 'submittedAt' => null, 'approvedBy' => null, 'mine' => false, 'stale' => false]);

    new ReplyApproval()->submit(stored_review(), 1, 'writer', new DateTimeImmutable('2026-03-20'));
    new ReplyApproval()->approve(stored_review(), 2, 'other', new DateTimeImmutable('2026-03-20'));

    expect(shown_draft())->toMatchArray(['submittedBy' => 'Wanda Writer', 'submittedAt' => '2026-03-20', 'approvedBy' => 'other']);

    onPage('r1', ['rating' => 1, 'updatedAt' => new DateTimeImmutable('2026-03-02 12:00:00 UTC')]);

    expect(shown_draft())->toMatchArray(['stale' => true]);
});

test('the page shows no reply that was already sent', function (): void {
    approvalOn();
    onPage('r1');
    written_by_another(ReplyState::Approved);
    new ReplyApproval()->posted('locations/2', 'r1', 'Thank you');
    reviewer(APPROVER);

    expect(shown_draft())->toBeNull();
});

test('a step that takes a checklist is refused without one', function (string $action, ReplyState $state, array $permissions): void {
    approvalOn();
    onPage('r1');
    $transport = googleAnswers();
    written_by_another($state);
    reviewer(['view reviews', ...$permissions]);

    act($action, ['version' => $state === ReplyState::Draft ? 1 : 3])->assertSessionHasErrors('checklist');

    expect(held())->toBe($state)->and(written($transport))->toBe([]);
})->with([
    'submit' => ['submit', ReplyState::Draft, ['create review replies']],
    'send' => ['send', ReplyState::Approved, ['send review replies']],
]);

test('a send that does not match the approved reply sends nothing', function (?ReplyState $state, int $version): void {
    approvalOn();
    onPage('r1');
    $transport = googleAnswers();

    if ($state instanceof ReplyState) {
        written_by_another($state);
    }

    reviewer(['view reviews', 'send review replies']);

    act('send', step($version))->assertSessionHasErrors('reply');

    expect(written($transport))->toBe([])->and(ReplyAcknowledgementRecord::query()->count())->toBe(0);
})->with([
    'no reply' => [null, 1],
    'an earlier version' => [ReplyState::Approved, 2],
]);

test('deleting a review deletes its own unsent reply and no other', function (): void {
    onPage('r1');
    draft_row(['location' => 'locations/1']);
    draft_row(['review_id' => 'r2']);
    draft_row([]);

    app(ReviewStore::class)->delete('locations/2', 'r1');

    expect(draft_states())->toBe(['approved locations/1 3', 'approved locations/2 3']);
});

test('a queued retry of an approved reply takes only the permission to send', function (): void {
    approvalOn();
    onPage('r1');
    $transport = googleAnswers();
    written_by_another(ReplyState::Approved);
    $sender = reviewer(['view reviews', 'send review replies']);
    $users = Mockery::mock(User::getFacadeRoot())->makePartial();
    $users->shouldReceive('find')->with('reviewer')->andReturn($sender);
    User::swap($users);

    new RetryReviewReply(ReplyAction::Post, 'accounts/1/locations/2/reviews/r1', 'Thank you', 2, 'reviewer')
        ->handle(app(ReviewReplies::class), app(ReviewPolicy::class), app(ReviewStore::class));

    expect(written($transport))->toHaveCount(1);
});

test('a reply held for one review is no reply to another of the same listing', function (): void {
    draft_row(['review_id' => 'r2']);

    expect(app(ReplyApproval::class)->find('locations/2', 'r1'))->toBeNull();
});

test('a send that was not approved is refused and logged', function (): void {
    approvalOn();
    onPage('r1');
    googleAnswers();
    written_by_another(ReplyState::Approved);
    $log = Log::spy();

    $result = app(ReviewReplies::class)->post('accounts/1/locations/2/reviews/r1', 'Other words');

    $log->shouldHaveReceived('warning')->once()->with('A reply post for accounts/1/locations/2/reviews/r1 was not sent: '.$result->message);
});

test('an approved reply Google rejects returns to draft, and one it takes is posted', function (string $google, ReplyState $left): void {
    approvalOn();
    onPage('r1');
    googleAnswers(new HttpResponse(200, json_encode(['comment' => 'Thank you', 'reviewReplyState' => $google], JSON_THROW_ON_ERROR)));
    written_by_another(ReplyState::Approved);

    app(ReviewReplies::class)->post('accounts/1/locations/2/reviews/r1', 'Thank you');

    expect(held())->toBe($left);
})->with([['REJECTED', ReplyState::Draft], ['APPROVED', ReplyState::Posted]]);

test('a draft over the limit Google sets is not saved', function (): void {
    onPage('r1');

    $why = new ReplyApproval()->save(stored_review(), str_repeat('t', 4097), 0, 'writer');

    expect($why)->toBe('The reply is 4097 bytes, over the 4096-byte limit Google sets.')->and(held())->toBeNull();
});

test('a submitted reply is not approved once its review has changed', function (): void {
    onPage('r1');
    written_by_another();
    onPage('r1', ['comment' => 'Rude staff', 'updatedAt' => new DateTimeImmutable('2026-03-02 12:00:00 UTC')]);

    $why = new ReplyApproval()->approve(stored_review(), 2, 'other', new DateTimeImmutable('2026-03-21'));

    expect($why)->toContain('The review changed')->and(held())->toBe(ReplyState::Submitted);
});

/**
 * Post to the templates page as the signed-in user, with the checklist ticked unless it is given.
 *
 * @param  array<string, mixed>  $data  The template.
 * @return TestResponse<Response>
 */
function post_template(array $data, string $action = 'save'): TestResponse
{
    return test()->from(Values::str(cp_route('listings-management.reviews.templates')))
        ->post(Values::str(cp_route('listings-management.reviews.templates.'.$action)), ['checklist' => array_keys(app(ReplyGuardrail::class)->checklist()), ...$data]);
}

/**
 * @return list<array{name: string, text: string}>
 */
function saved_templates(): array
{
    return array_map(static fn (array $one): array => ['name' => $one['name'], 'text' => $one['text']], app(ReplyTemplates::class)->all());
}

test('a template is saved with the checklist, which is recorded against it', function (): void {
    reviewer(PAGE_EDITOR);
    Date::setTestNow('2026-03-20 10:00:00 UTC');

    post_template(['name' => ' Thanks ', 'text' => 'Thank you for visiting {location}.'])->assertSessionHasNoErrors();
    $id = app(ReplyTemplates::class)->all()[0]['id'];
    $record = ReplyAcknowledgementRecord::query()->sole()->getAttributes();

    expect(saved_templates())->toBe([['name' => 'Thanks', 'text' => 'Thank you for visiting {location}.']])
        ->and($record)->toMatchArray(['location' => 'reply-template', 'review_id' => (string) $id, 'acknowledged_by' => 'reviewer', 'reply_hash' => hash('sha256', 'Thank you for visiting {location}.')])
        ->and(ReplyTemplateRecord::query()->sole()->getAttributes()['updated_by'])->toBe('reviewer');
});

test('a template is changed, and deleted', function (): void {
    reviewer(PAGE_EDITOR);
    Toast::shouldReceive('toArray')->andReturn([]);
    Toast::shouldReceive('clear');
    Toast::shouldReceive('success')->twice()->with('Template saved.');
    Toast::shouldReceive('success')->once()->with('Template deleted.');
    post_template(['name' => 'Thanks', 'text' => 'Thank you.']);
    $id = app(ReplyTemplates::class)->all()[0]['id'];

    post_template(['id' => $id, 'name' => 'Sorry', 'text' => 'We are sorry.'])->assertSessionHasNoErrors();
    expect(saved_templates())->toBe([['name' => 'Sorry', 'text' => 'We are sorry.']]);

    post_template(['id' => $id], 'delete');
    expect(saved_templates())->toBe([]);

    post_template(['id' => $id, 'name' => 'Late', 'text' => 'Too late.'])->assertSessionHasErrors(['template' => 'That template was deleted while you were editing it. Save again to keep this as a new one.']);
    expect(saved_templates())->toBe([]);
});

test('templates are listed by name', function (): void {
    reviewer(PAGE_EDITOR);
    post_template(['name' => 'B', 'text' => 'Second']);
    post_template(['name' => 'A', 'text' => 'First']);

    $props = Values::arr(Values::arr($this->get(Values::str(cp_route('listings-management.reviews.templates')), ['X-Inertia' => 'true'])->assertOk()->json())['props']);

    expect(array_column(Values::arr($props['templates']), 'name'))->toBe(['A', 'B'])
        ->and($props['placeholders'])->toBe(['{location}', '{provider}'])
        ->and($props['maxBytes'])->toBe(ReviewReplies::MAX_BYTES)
        ->and($props['saveUrl'])->toBe(cp_route('listings-management.reviews.templates.save'))
        ->and($props['deleteUrl'])->toBe(cp_route('listings-management.reviews.templates.delete'))
        ->and($props['reviewsUrl'])->toBe(cp_route('listings-management.reviews'))
        ->and($props['guardrail'])->toBe(['warning' => app(ReplyGuardrail::class)->warning(), 'checklist' => app(ReplyGuardrail::class)->checklist()]);
});

// The route turns a visitor away first, so the controller is asked directly
test('the templates controller refuses a request with no user', function (): void {
    try {
        app()->call([app(ReplyTemplatesController::class), 'index']);
    } catch (HttpException $httpException) {
        expect($httpException->getStatusCode())->toBe(403);

        return;
    }

    test()->fail('No user was let in.');
});

// A request arrives trimmed, so the class is asked directly
test('a template trims what it is given', function (): void {
    $templates = app(ReplyTemplates::class);

    expect($templates->refusal(' ', 'Thank you'))->toBe('Give the template a name of up to 255 characters.')
        ->and($templates->refusal('Thanks', " \n "))->toBe('The template has no text.');

    $id = $templates->save(null, ' Thanks ', 'Thank you', 'someone', new DateTimeImmutable('2026-03-20'));

    expect($templates->all())->toBe([['id' => $id, 'name' => 'Thanks', 'text' => 'Thank you']]);
});

test('a template that may not be saved says why, and saves nothing', function (string $name, string $text, string $why): void {
    reviewer(PAGE_EDITOR);

    post_template(['name' => $name, 'text' => $text])->assertSessionHasErrors(['template' => $why]);

    expect(saved_templates())->toBe([])->and(ReplyAcknowledgementRecord::query()->count())->toBe(0);
})->with([
    'no name' => [' ', 'Thank you', 'Give the template a name of up to 255 characters.'],
    'a long name' => [str_repeat('n', 256), 'Thank you', 'Give the template a name of up to 255 characters.'],
    'no text' => ['Thanks', ' ', 'The template has no text.'],
    'too long' => ['Thanks', str_repeat('t', 4097), 'The template is 4097 bytes, over the 4096-byte limit Google sets on a reply.'],
    'a placeholder nothing fills' => ['Thanks', 'Dear {patient}, {location}', '{patient} is not a placeholder. Use {location} or {provider}.'],
    'a mistyped placeholder' => ['Thanks', 'See {provider name}.', '{provider name} is not a placeholder. Use {location} or {provider}.'],
]);

test('a name and a text at their limits are saved', function (): void {
    reviewer(PAGE_EDITOR);

    post_template(['name' => str_repeat('é', 255), 'text' => str_repeat('t', 4096)])->assertSessionHasNoErrors();

    expect(saved_templates())->toHaveCount(1);
});

test('a template is not saved without the checklist', function (): void {
    reviewer(PAGE_EDITOR);

    post_template(['name' => 'Thanks', 'text' => 'Thank you', 'checklist' => []])->assertSessionHasErrors('checklist');

    expect(saved_templates())->toBe([]);
});

test('writing replies does not let a user change templates', function (): void {
    reviewer(PAGE_REPLIER);

    $this->getJson(Values::str(cp_route('listings-management.reviews.templates')))->assertForbidden();
    $this->postJson(Values::str(cp_route('listings-management.reviews.templates.save')), ['name' => 'Thanks', 'text' => 'Thank you'])->assertForbidden();
    $this->postJson(Values::str(cp_route('listings-management.reviews.templates.delete')), ['id' => 1])->assertForbidden();

    expect(saved_templates())->toBe([]);
});

test('the reviews page offers templates to those who write replies, and their page to those who change them', function (array $permissions, int $offered, bool $managed): void {
    app(ReplyTemplates::class)->save(null, 'Thanks', 'Thank you', 'someone', new DateTimeImmutable('2026-03-20'));
    reviewer($permissions);

    $props = reviewsProps();

    expect($props['templates'])->toHaveCount($offered)
        ->and($props['templatesUrl'])->toBe($managed ? cp_route('listings-management.reviews.templates') : null);
})->with([
    'a reader' => [PAGE_READER, 0, false],
    'a writer' => [PAGE_REPLIER, 1, false],
    'an editor' => [PAGE_EDITOR, 0, true],
]);

test('a row names the entries a template is filled with', function (): void {
    onPage('r1', ['providerEntryId' => 'ann']);
    reviewer(PAGE_REPLIER);
    titled(['west' => 'West Clinic', 'ann' => 'Ann Example']);

    expect(Values::arr(Values::arr(Values::arr(reviewsProps()['list'])['rows'])[0])['names'])->toBe(['location' => 'West Clinic', 'provider' => 'Ann Example']);
});

test('a review with no provider names none', function (): void {
    onPage('r1');
    reviewer(PAGE_REPLIER);
    titled(['west' => 'West Clinic']);

    expect(Values::arr(Values::arr(Values::arr(reviewsProps()['list'])['rows'])[0])['names'])->toBe(['location' => 'West Clinic', 'provider' => null]);
});

test('a reply that still holds a placeholder is not sent', function (): void {
    onPage('r1');
    reviewer(PAGE_REPLIER);
    $transport = googleAnswers();

    act('reply', ['comment' => 'Thank you, {provider}', 'checklist' => array_keys(app(ReplyGuardrail::class)->checklist())])
        ->assertSessionHasErrors(['reply' => 'The reply still holds the placeholder {provider}. Replace it with the name, or take it out.']);

    expect(written($transport))->toBe([]);
});

test('a draft that still holds a placeholder is kept but not submitted', function (): void {
    approvalOn();
    onPage('r1');
    reviewer(['view reviews', 'create review replies']);

    act('draft', ['comment' => 'Thank you, {provider}', 'version' => 0])->assertSessionHasNoErrors();
    act('submit', ['version' => 1, 'checklist' => array_keys(app(ReplyGuardrail::class)->checklist())])
        ->assertSessionHasErrors(['reply' => 'The reply still holds the placeholder {provider}. Replace it with the name, or take it out.']);

    expect(app(ReplyApproval::class)->find('locations/2', 'r1')?->state)->toBe(ReplyState::Draft);
});

test('a site that has not migrated for templates keeps its reviews page', function (): void {
    onPage('r1');
    reviewer(PAGE_REPLIER);
    Schema::drop('listings_reply_templates');

    expect(reviewsProps()['templates'])->toBe([])->and(listed())->toBe(['r1']);
});

test('the templates page is not linked where the policy would refuse it', function (): void {
    reviewer(PAGE_EDITOR);
    app()->offsetUnset(EntryScope::class);

    expect(reviewsProps()['templatesUrl'])->toBeNull();
    $this->getJson(Values::str(cp_route('listings-management.reviews.templates')))->assertForbidden();
});

/**
 * The rows of one review's history without their times, as `from>to by: text`.
 *
 * @return list<string>
 */
function steps_of(string $id = 'r1'): array
{
    return array_map(
        static fn (array $row): string => sprintf('%s>%s %s: %s', $row['from'] ?? 'none', $row['to'], $row['by'] ?? 'nobody', $row['comment'] ?? ''),
        app(ReplyHistory::class)->of('locations/2', $id),
    );
}

test('every step on the approval path adds a row, and no row is rewritten', function (): void {
    Date::setTestNow('2026-03-20 10:00:00 UTC');
    approvalOn();
    onPage('r1');
    googleAnswers();
    $approval = new ReplyApproval;

    $approval->save(stored_review(), 'First', 0, 'writer');
    $approval->save(stored_review(), 'First', 1, 'writer');
    $approval->save(stored_review(), 'Thank you', 1, 'editor');
    $approval->submit(stored_review(), 2, 'writer', new DateTimeImmutable('2026-03-20'));
    $approval->reject(stored_review(), 3, 'other');
    $approval->submit(stored_review(), 4, 'writer', new DateTimeImmutable('2026-03-20'));
    $approval->approve(stored_review(), 5, 'other', new DateTimeImmutable('2026-03-20'));

    app(ReviewReplies::class)->post('accounts/1/locations/2/reviews/r1', 'Thank you', by: 'sender');

    expect(steps_of())->toBe([
        'none>draft writer: First',
        'draft>draft editor: Thank you',
        'draft>submitted writer: Thank you',
        'submitted>returned other: Thank you',
        'draft>submitted writer: Thank you',
        'submitted>approved other: Thank you',
        'approved>posted sender: Thank you',
    ])->and(app(ReplyHistory::class)->of('locations/2', 'r1')[0]['at'])->toStartWith('2026-03-20 10:00:00');
});

test('a step that is refused adds no row', function (): void {
    onPage('r1');
    $approval = new ReplyApproval;
    $approval->save(stored_review(), 'Thank you', 0, 'writer');

    $approval->save(stored_review(), 'Other', 0, 'writer');
    $approval->approve(stored_review(), 1, 'other', new DateTimeImmutable('2026-03-20'));

    expect(steps_of())->toBe(['none>draft writer: Thank you']);
});

test('a step that cannot be recorded is not taken', function (): void {
    onPage('r1');
    $approval = new ReplyApproval;
    $approval->save(stored_review(), 'Thank you', 0, 'writer');
    Schema::drop('listings_reply_history');

    expect(fn (): ?string => $approval->submit(stored_review(), 1, 'writer', new DateTimeImmutable('2026-03-20')))->toThrow(QueryException::class)
        ->and(held())->toBe(ReplyState::Draft)
        ->and(fn (): ?string => $approval->save(stored_review(), 'Other', 1, 'writer'))->toThrow(QueryException::class)
        ->and($approval->find('locations/2', 'r1')?->comment)->toBe('Thank you');
});

test('a reply sent in one step, edited and deleted leaves a row for each', function (): void {
    onPage('r1');
    reviewer(PAGE_REPLIER);
    googleAnswers();

    act('reply', ['comment' => 'Thank you', 'checklist' => ['no_patient', 'no_health_information']])->assertSessionHasNoErrors();
    act('reply', ['comment' => 'Thank you', 'checklist' => ['no_patient', 'no_health_information']]);
    act('delete-reply');

    expect(steps_of())->toBe([
        'none>posted reviewer: Thank you',
        'posted>posted reviewer: Thank you',
        'posted>deleted reviewer: Thank you',
    ]);
});

test('a reply Google rejects is recorded as rejected', function (): void {
    onPage('r1');
    googleAnswers(new HttpResponse(200, json_encode(['comment' => 'Thank you', 'reviewReplyState' => 'REJECTED'], JSON_THROW_ON_ERROR)));

    app(ReviewReplies::class)->post('accounts/1/locations/2/reviews/r1', 'Thank you');

    expect(steps_of())->toBe(['none>posted nobody: Thank you', 'posted>rejected nobody: Thank you']);
});

test('a reply Google took is not reported as failed where its row cannot be written', function (): void {
    Exceptions::fake();
    onPage('r1');
    googleAnswers();
    Schema::drop('listings_reply_history');

    $result = app(ReviewReplies::class)->post('accounts/1/locations/2/reviews/r1', 'Thank you');

    expect($result->status)->toBe(ReplyStatus::Sent);
    Exceptions::assertReported(QueryException::class);
});

test('the history stays when the review is deleted, and says why its unsent reply stopped', function (): void {
    onPage('r1');
    new ReplyApproval()->save(stored_review(), 'Thank you', 0, 'writer');

    app(ReviewStore::class)->delete('locations/2', 'r1');

    expect(steps_of())->toBe(['none>draft writer: Thank you', 'draft>removed nobody: Thank you']);
});

test('a row on the page carries its history to those who may read the review', function (): void {
    Date::setTestNow('2026-03-20 10:00:00 UTC');
    onPage('r1');
    new ReplyApproval()->save(stored_review(), 'Thank you', 0, 'writer');
    reviewer(PAGE_READER);

    expect(Values::arr(Values::arr(Values::arr(reviewsProps()['list'])['rows'])[0])['history'])
        ->toBe([['comment' => 'Thank you', 'from' => null, 'to' => 'draft', 'by' => 'writer', 'at' => '2026-03-20 10:00', 'version' => 1]]);
});

test('a site that has not migrated for the history keeps its reviews page', function (): void {
    onPage('r1');
    reviewer(PAGE_READER);
    Schema::drop('listings_reply_history');

    expect(listed())->toBe(['r1']);
});

test('the history of a review outside the scope is not on the page', function (): void {
    onPage('r1');
    new ReplyApproval()->save(stored_review(), 'Held words', 0, 'writer');
    reviewer(PAGE_READER, []);

    expect(json_encode(reviewsProps(), JSON_THROW_ON_ERROR))->not->toContain('Held words');
});

test('a draft written after a reply was deleted follows the deletion', function (): void {
    // The deletion is confirmed after the time the fake Google gives the reply
    Date::setTestNow('2026-03-22 10:00:00 UTC');
    onPage('r1');
    googleAnswers();
    $approval = new ReplyApproval;
    $approval->save(stored_review(), 'Thank you', 0, 'writer');

    app(ReviewReplies::class)->post('accounts/1/locations/2/reviews/r1', 'Thank you', by: 'sender');
    ReplyDraftRecord::query()->update(['state' => ReplyState::Posted->value]);
    app(ReviewReplies::class)->delete('accounts/1/locations/2/reviews/r1', by: 'sender');

    $approval->save(stored_review(), 'Again', 0, 'writer');

    expect(array_slice(steps_of(), -1))->toBe(['deleted>draft writer: Again']);
});

test('a step Google took is recorded even where the reply cannot be kept here', function (string $change): void {
    onPage('r1', ['replyComment' => 'Thank you']);
    googleAnswers();
    DB::statement("create trigger hold_review before update on listings_review_versions begin select raise(abort, 'held'); end");

    $replies = app(ReviewReplies::class);
    $send = $change === 'post'
        ? fn () => $replies->post('accounts/1/locations/2/reviews/r1', 'Thank you')
        : fn () => $replies->delete('accounts/1/locations/2/reviews/r1');

    expect($send)->toThrow(QueryException::class)
        ->and(app(ReplyHistory::class)->of('locations/2', 'r1'))->toHaveCount(1);
})->with(['post', 'delete']);

test('the history of a review holds only its own steps', function (): void {
    $history = app(ReplyHistory::class);
    $history->record('locations/2', 'r1', 'Ours', null, 'draft', 'writer');
    $history->record('locations/2', 'r2', 'Another review', null, 'draft', 'writer');
    $history->record('locations/3', 'r1', 'Another location', null, 'draft', 'writer');

    expect(array_column($history->of('locations/2', 'r1'), 'comment'))->toBe(['Ours']);
});

test('deleting a reply to a review that is not stored is still recorded', function (): void {
    googleAnswers();

    app(ReviewReplies::class)->delete('accounts/1/locations/2/reviews/gone', by: 'sender');

    expect(steps_of('gone'))->toBe(['posted>deleted sender: ']);
});

test('a row keeps the rest of itself beside its history, with a user named', function (): void {
    onPage('r1');
    $user = reviewer(PAGE_READER);
    $user->set('name', 'Ann Reader');

    $users = Mockery::mock(User::getFacadeRoot())->makePartial();
    $users->shouldReceive('find')->with('reviewer')->andReturn($user);
    User::swap($users);
    app(ReplyHistory::class)->record('locations/2', 'r1', 'Thank you', null, 'draft', 'reviewer');

    $row = Values::arr(Values::arr(Values::arr(reviewsProps()['list'])['rows'])[0]);

    expect($row['reviewId'])->toBe('r1')
        ->and(Values::arr(Values::arr($row['history'])[0])['by'])->toBe('Ann Reader');
});

/** A lead who assigns, two writers, an approver, one who reads and one scoped elsewhere. */
const TEAM = [
    'lead' => [['view reviews', 'assign reviews'], null],
    'writer' => [['view reviews', 'create review replies'], ['west']],
    'far' => [['view reviews', 'create review replies', 'approve review replies'], ['east']],
    'other' => [['view reviews', 'approve review replies'], ['west']],
    'both' => [['view reviews', 'create review replies', 'approve review replies'], ['west']],
    'reader' => [['view reviews'], ['west']],
];

/**
 * Keep these users, each with a role of its own, and sign one in.
 *
 * @param  array<string, array{list<string>, ?list<string>}>  $members  Permissions and entries by user id.
 */
function team(string $signedIn, array $members = TEAM): void
{
    $users = [];
    $roles = [];

    foreach ($members as $id => [$permissions]) {
        $role = new FileRole;
        $role->handle($id);
        $role->permissions(['access cp', ...$permissions]);
        $roles[$id] = $role;
    }

    Role::shouldReceive('find')->andReturnUsing(static fn (string $handle): mixed => $roles[$handle] ?? null);

    foreach (array_keys($members) as $id) {
        $user = User::make();

        if (! $user instanceof FileUser) {
            throw new RuntimeException('The test application does not keep its users in files.');
        }

        $user->id($id);
        $user->email($id.'@example.com');
        $user->set('name', ucfirst($id));
        $user->assignRole($id);
        $users[$id] = $user;
    }

    app()->instance('listings.test.team', $users);

    // One mock a test: a second call only changes who it finds
    if (! User::getFacadeRoot() instanceof MockInterface) {
        $facade = Mockery::mock(User::getFacadeRoot())->makePartial();
        $facade->shouldReceive('all')->andReturnUsing(static fn (): UserCollection => UserCollection::make(array_values(kept_team())));
        $facade->shouldReceive('find')->andReturnUsing(static fn (string $id): ?FileUser => kept_team()[$id] ?? null);
        User::swap($facade);
    }

    app()->instance(EntryScope::class, new InMemoryEntryScope(array_map(static fn (array $member): ?array => $member[1], $members)));
    test()->actingAs($users[$signedIn]);
}

/**
 * @return array<array-key, FileUser>
 */
function kept_team(): array
{
    return array_filter(Values::arr(app('listings.test.team')), static fn (mixed $user): bool => $user instanceof FileUser);
}

/**
 * The first listed row's assignment.
 *
 * @return array<array-key, mixed>
 */
function assignment(): array
{
    return Values::arr(Values::arr(Values::arr(Values::arr(reviewsProps()['list'])['rows'])[0])['assignment']);
}

/**
 * The ids the page offers for one of the two choices.
 *
 * @return list<mixed>
 */
function offered(string $choice): array
{
    return array_column(Values::arr(assignment()[$choice] ?? null), 'value');
}

test('a review is assigned, shows its assignee, and returns to the shared queue', function (): void {
    approvalOn();
    Date::setTestNow('2026-03-20 10:00:00 UTC');
    onPage('r1');
    team('lead');
    Toast::shouldReceive('toArray')->andReturn([]);
    Toast::shouldReceive('clear');
    Toast::shouldReceive('success')->once()->with('Review assigned.')->ordered();
    Toast::shouldReceive('success')->once()->with('Review returned to the shared queue.')->ordered();

    expect(offered('assignees'))->toBe(['writer', 'both'])
        ->and(listed('queue=unassigned'))->toBe(['r1']);

    act('assign', ['user' => 'writer'])->assertSessionHasNoErrors();

    expect(assignment())->toMatchArray(['assignee' => 'Writer', 'assigneeId' => 'writer'])
        ->and(Values::arr(assignment()['assignees'])[0])->toBe(['value' => 'writer', 'label' => 'Writer'])
        ->and(listed('queue=unassigned'))->toBe([])
        ->and(listed())->toBe(['r1'])
        ->and(ReviewAssignmentRecord::query()->sole()->getAttributes())->toMatchArray(['assigned_by' => 'lead', 'assigned_at' => '2026-03-20 10:00:00.000000']);

    act('assign', ['user' => ''])->assertSessionHasNoErrors();

    expect(assignment()['assignee'])->toBeNull()->and(listed('queue=unassigned'))->toBe(['r1']);
});

test('a review is assigned only to someone who can reply to it', function (string $who): void {
    approvalOn();
    onPage('r1', ['locationEntryId' => 'west']);
    team('lead');

    act('assign', ['user' => $who])->assertSessionHasErrors('assignment');

    expect(ReviewAssignmentRecord::query()->count())->toBe(0);
})->with(['out of scope' => 'far', 'a reader' => 'reader', 'nobody known' => 'gone']);

test('a person who may not assign is refused and offered no choices', function (string $who): void {
    approvalOn();
    onPage('r1');
    written_by_another();
    team($who);

    refused('assign', ['user' => 'writer']);
    refused('assign-approver', ['user' => 'other']);

    expect(ReviewAssignmentRecord::query()->count())->toBe(0)
        ->and(array_keys(assignment()))->toBe(['assignee', 'assigneeId', 'approver', 'approverId']);
})->with(['reader', 'writer']);

test('nobody assigns a review outside their scope or one that is not stored', function (): void {
    onPage('r1', ['locationEntryId' => 'north']);
    team('lead', [...TEAM, 'lead' => [['view reviews', 'assign reviews'], ['west']]]);

    refused('assign', ['user' => '']);
    refused('assign', ['user' => ''], 'gone');
});

test('approval is asked only of someone who may approve the reply and wrote none of it', function (): void {
    approvalOn();
    onPage('r1');
    $approval = new ReplyApproval;
    $approval->save(stored_review(), 'Thank you', 0, 'both');
    $approval->submit(stored_review(), 1, 'both', new DateTimeImmutable('2026-03-20'));
    team('lead');
    Toast::shouldReceive('toArray')->andReturn([]);
    Toast::shouldReceive('clear');
    Toast::shouldReceive('success')->once()->with('Approval assigned.')->ordered();
    Toast::shouldReceive('success')->once()->with('Approval returned to the shared queue.')->ordered();

    expect(offered('approvers'))->toBe(['other']);

    foreach (['both', 'far', 'reader', 'gone'] as $who) {
        act('assign-approver', ['user' => $who])->assertSessionHasErrors('assignment');
    }

    expect(ReviewAssignmentRecord::query()->count())->toBe(0);

    act('assign-approver', ['user' => 'other'])->assertSessionHasNoErrors();
    expect(assignment())->toMatchArray(['approver' => 'Other', 'approverId' => 'other', 'assignee' => null]);

    act('assign-approver', ['user' => ''])->assertSessionHasNoErrors();
    expect(assignment()['approver'])->toBeNull();
});

test('approval is not asked for a reply that is not waiting for it', function (ReplyState $state): void {
    approvalOn();
    onPage('r1');
    written_by_another($state);
    team('lead');

    act('assign-approver', ['user' => 'other'])->assertSessionHasErrors('assignment');

    expect(assignment())->not->toHaveKey('approvers');
})->with([ReplyState::Draft, ReplyState::Approved]);

test('with approval off a review goes only to someone who can send a reply', function (): void {
    onPage('r1');
    team('lead', [...TEAM, 'sender' => [['view reviews', 'create review replies', 'send review replies'], null]]);

    expect(offered('assignees'))->toBe(['sender']);

    act('assign', ['user' => 'writer'])->assertSessionHasErrors('assignment');
    act('assign', ['user' => 'sender'])->assertSessionHasNoErrors();
});

test('a request to approve ends when the reply moves on', function (Closure $change): void {
    onPage('r1');
    written_by_another();
    $assignments = app(ReviewAssignments::class);
    $assignments->assign(stored_review(), 'both', 'lead', new DateTimeImmutable('2026-03-20'));
    $assignments->assignApprover(stored_review(), 'other', 'lead', new DateTimeImmutable('2026-03-20'));

    $change(new ReplyApproval);

    expect($assignments->of('locations/2', 'r1'))->toBe(['assignee' => 'both', 'approver' => null]);
})->with([
    'edited' => [static fn (ReplyApproval $approval): ?string => $approval->save(stored_review(), 'Thanks again', 2, 'other')],
    'approved' => [static fn (ReplyApproval $approval): ?string => $approval->approve(stored_review(), 2, 'other', new DateTimeImmutable('2026-03-20'))],
    'returned' => [static fn (ReplyApproval $approval): ?string => $approval->reject(stored_review(), 2, 'other')],
]);

test('an approval asked of someone who can no longer approve leaves their assignments', function (): void {
    approvalOn();
    onPage('r1');
    written_by_another();
    app(ReviewAssignments::class)->assignApprover(stored_review(), 'writer', 'lead', new DateTimeImmutable('2026-03-20'));
    team('writer');

    expect(listed('queue=mine'))->toBe([]);
});

test('the approval queue narrows nothing with approval off', function (): void {
    onPage('r1');
    team('lead');

    expect(listed('queue=approval'))->toBe(['r1']);
});

test('who is asked to approve is not told to a reader', function (): void {
    approvalOn();
    onPage('r1');
    written_by_another();
    app(ReviewAssignments::class)->assignApprover(stored_review(), 'other', 'lead', new DateTimeImmutable('2026-03-20'));
    team('reader');

    expect(assignment())->toMatchArray(['approver' => null, 'approverId' => null]);
});

test('an assigned user with no name is shown by their address', function (): void {
    onPage('r1');
    app(ReviewAssignments::class)->assign(stored_review(), 'writer', 'lead', new DateTimeImmutable('2026-03-20'));
    team('lead');
    kept_team()['writer']->remove('name');

    expect(assignment()['assignee'])->toBe('writer@example.com');
});

test('approval is not asked where no reply was written', function (): void {
    approvalOn();
    onPage('r1');
    team('lead');

    act('assign-approver', ['user' => 'other'])->assertSessionHasErrors('assignment');
});

test('an assignment is the one of that review and location', function (): void {
    onPage('r1');
    $at = new DateTimeImmutable('2026-03-20');

    foreach ([['locations/9', 'r1', 'x'], ['locations/2', 'r9', 'y']] as [$location, $review, $who]) {
        ReviewAssignmentRecord::query()->create(['location' => $location, 'review_id' => $review, 'assignee' => $who, 'approver' => $who, 'assigned_by' => 'lead', 'assigned_at' => $at]);
    }

    $assignments = app(ReviewAssignments::class);

    expect($assignments->of('locations/2', 'r1'))->toBe(['assignee' => null, 'approver' => null]);

    written_by_another();

    // Another review's request to approve stays
    expect(ReviewAssignmentRecord::query()->orderBy('assignee')->pluck('approver')->all())->toBe(['x', 'y']);
});

test('the assignments controller refuses a request with no user', function (): void {
    onPage('r1');

    try {
        app()->call([app(ReviewAssignmentsController::class), 'assignee'], ['request' => Request::create('/', 'POST', ['location' => 'locations/2', 'review' => 'r1'])]);
    } catch (HttpException $httpException) {
        expect($httpException->getStatusCode())->toBe(403);

        return;
    }

    test()->fail('No user was let in.');
});

test('there is no asking for approval with approval off', function (): void {
    onPage('r1');
    team('lead');
    app(ReviewAssignments::class)->assignApprover(stored_review(), 'other', 'lead', new DateTimeImmutable('2026-03-20'));

    $this->postJson(Values::str(cp_route('listings-management.reviews.assign-approver')), ['location' => 'locations/2', 'review' => 'r1', 'user' => 'other'])->assertNotFound();

    expect(assignment())->toMatchArray(['approver' => null, 'approverId' => null])->not->toHaveKey('approvers');
});

test('a user sees their own assignments, and none once their scope is lost', function (): void {
    approvalOn();
    foreach (['mine', 'theirs', 'asked', 'unasked'] as $id) {
        onPage($id);
    }

    $assignments = app(ReviewAssignments::class);
    $at = new DateTimeImmutable('2026-03-20');
    $find = static fn (string $id): StoredReview => stored_review($id);
    $assignments->assign($find('mine'), 'both', 'lead', $at);
    $assignments->assign($find('theirs'), 'writer', 'lead', $at);
    // Asked to approve a reply that is waiting, and one that is no longer
    $assignments->assignApprover($find('asked'), 'both', 'lead', $at);
    $assignments->assignApprover($find('unasked'), 'both', 'lead', $at);
    draft_row(['review_id' => 'asked', 'state' => ReplyState::Submitted->value]);
    draft_row(['review_id' => 'unasked', 'state' => ReplyState::Draft->value]);

    team('both');
    expect(listed('queue=mine'))->toEqualCanonicalizing(['mine', 'asked']);

    team('both', [...TEAM, 'both' => [['view reviews', 'create review replies'], ['east']]]);
    expect(listed('queue=mine'))->toBe([])->and(listed())->toBe([]);
});

test('the approval queue lists the submitted replies the user may approve', function (): void {
    Date::setTestNow('2026-03-20 10:00:00 UTC');
    approvalOn();

    foreach (['waiting', 'fresh', 'own', 'draft', 'none'] as $id) {
        onPage($id);
    }

    onPage('elsewhere', ['locationEntryId' => 'east']);
    draft_row(['review_id' => 'waiting', 'state' => ReplyState::Submitted->value, 'submitted_at' => '2026-03-17 10:00:00.000000']);
    draft_row(['review_id' => 'fresh', 'state' => ReplyState::Submitted->value, 'submitted_at' => '2026-03-20 09:00:00.000000']);
    draft_row(['review_id' => 'own', 'state' => ReplyState::Submitted->value, 'authors' => '["other"]']);
    draft_row(['review_id' => 'draft', 'state' => ReplyState::Draft->value]);
    draft_row(['review_id' => 'elsewhere', 'state' => ReplyState::Submitted->value]);
    $assignments = app(ReviewAssignments::class);
    $assignments->assignApprover(stored_review('waiting'), 'other', 'lead', new DateTimeImmutable('2026-03-20'));

    team('other');

    expect(listed('queue=approval'))->toEqualCanonicalizing(['waiting', 'fresh'])
        ->and(listed('queue=approval&waiting=1'))->toBe(['waiting'])
        ->and(listed('queue=approval&waiting=3'))->toBe(['waiting'])
        ->and(listed('queue=approval&waiting=7'))->toBe([])
        ->and(listed('queue=approval&approver=me'))->toBe(['waiting'])
        ->and(listed('queue=approval&approver=other'))->toBe(['waiting'])
        ->and(listed('queue=approval&approver=unassigned'))->toBe(['fresh'])
        // The filters of the approval queue narrow nothing outside it
        ->and(listed('waiting=7&approver=me'))->toHaveCount(5);

    team('reader');
    expect(listed('queue=approval'))->toBe([]);
});

test('a site that has not migrated for assignments lists every review and offers none', function (string $queue): void {
    onPage('r1');
    team('lead');
    Schema::drop('listings_review_assignments');

    $props = reviewsProps('queue='.$queue);

    expect($props['assignable'])->toBeFalse()
        ->and(listed('queue='.$queue))->toBe(['r1'])
        ->and(Values::arr(Values::arr(Values::arr($props['list'])['rows'])[0]))->not->toHaveKey('assignment');
})->with(['mine', 'unassigned', 'approval']);

test('the page says where an assignment goes and who is looking', function (): void {
    team('lead');
    $props = reviewsProps();

    expect($props)->toMatchArray([
        'assignable' => true,
        'me' => 'lead',
        'assignUrl' => cp_route('listings-management.reviews.assign'),
        'assignApproverUrl' => cp_route('listings-management.reviews.assign-approver'),
    ]);
});

/**
 * The versions the review's history names, oldest first.
 *
 * @return list<?int>
 */
function versions_of(): array
{
    return array_column(new ReplyHistory()->of('locations/2', 'r1'), 'version');
}

test('each step of a saved reply names the version it made', function (): void {
    onPage('r1');
    $approval = new ReplyApproval;
    $approval->save(stored_review(), 'Thank you', 0, 'writer');
    $approval->save(stored_review(), 'Thank you so much', 1, 'writer');
    $approval->submit(stored_review(), 2, 'writer', new DateTimeImmutable('2026-03-20'));
    $approval->approve(stored_review(), 3, 'other', new DateTimeImmutable('2026-03-20'));

    expect(versions_of())->toBe([1, 2, 3, 4]);
});

test('a send is held to the version it names', function (): void {
    onPage('r1');
    config()->set('aether-listings-management.reviews.approval', true);
    $approval = new ReplyApproval;
    $approval->save(stored_review(), 'Thank you', 0, 'writer');
    $approval->submit(stored_review(), 1, 'writer', new DateTimeImmutable('2026-03-20'));
    $approval->approve(stored_review(), 2, 'other', new DateTimeImmutable('2026-03-20'));

    expect($approval->unapproved(stored_review(), 'Thank you', 3))->toBeNull()
        ->and($approval->unapproved(stored_review(), 'Thank you'))->toBeNull()
        ->and($approval->unapproved(stored_review(), 'Thank you', 2))->not->toBeNull();
});

test('a version is read as a number where the database gives text', function (): void {
    onPage('r1');
    new ReplyApproval()->save(stored_review(), 'Thank you', 0, 'writer');
    DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

    expect(versions_of())->toBe([1]);
});
