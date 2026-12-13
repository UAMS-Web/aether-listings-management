<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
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
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ReviewsController;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ListingAccounts;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyApproval;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyGuardrail;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyState;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyStatus;
use UAMSWeb\Aether\People\ListingsManagement\Replies\RetryReviewReply;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReviewReplies;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ReviewFilters;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ReviewList;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyAcknowledgementRecord;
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
covers(ReviewsController::class, RetryReviewReply::class, ReviewList::class, ReviewFilters::class, ReplyGuardrail::class, ReplyApproval::class, ListingAccounts::class, ServiceProvider::class);

const PAGE_READER = ['view reviews'];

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
        'reply' => ['comment' => 'Thank you', 'state' => 'REJECTED', 'violation' => 'PII'],
        'acknowledged' => false,
        'needsReply' => false,
        'canReply' => false,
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
        'location' => 'a', 'provider' => 'b', 'rating' => '2', 'reply' => 'none', 'from' => '2026-03-01', 'to' => '2026-03-02', 'acknowledged' => 'yes', 'needs_reply' => 'no',
    ])->and(reviewsProps('rating=0&reply=all&acknowledged=maybe')['filters'])->toBe([
        'location' => '', 'provider' => '', 'rating' => '', 'reply' => '', 'from' => '', 'to' => '', 'acknowledged' => '', 'needs_reply' => '',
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

    $why = new ReplyApproval()->exclusive('locations/2', 'r1', static fn (): ?string => new ReplyApproval(0)->reject($review, 3));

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
