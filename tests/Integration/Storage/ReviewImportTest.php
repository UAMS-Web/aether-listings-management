<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\V4ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\Import\ImportReviews;
use UAMSWeb\Aether\People\ListingsManagement\Import\ListingResult;
use UAMSWeb\Aether\People\ListingsManagement\Import\Plan;
use UAMSWeb\Aether\People\ListingsManagement\Import\ReviewImport;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyChanges;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyRequests;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewImportRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewImportSeenRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

/**
 * Google as the import sees it: the listings of each account group, and each
 * listing's pages of reviews by page token.
 */
final class FakeGoogle
{
    /** @var array<string, list<string>|HttpResponse> Account group => its listings, or the refusal. */
    public array $accounts = ['accounts/1' => ['locations/1']];

    /** @var array<string, HttpResponse> `locations/1` and page token, joined by `?` => the page. */
    public array $pages = [];

    public ?HttpResponse $token = null;

    public FakeTransport $transport;

    public Gateways $gateways;

    public function __construct()
    {
        $this->gateways = new Gateways;
        $this->transport = new FakeTransport(function (string $method, string $url): ?HttpResponse {
            if (str_contains($url, 'oauth2')) {
                return $this->token;
            }

            if (preg_match('#(accounts/\d+)/(locations/\d+)/reviews#', $url, $match) === 1) {
                return $this->pages[$match[2].'?'.self::token($url)] ?? FakeTransport::json([]);
            }

            $listings = $this->accounts[(string) preg_replace('#^.*/(accounts/\d+)/.*$#', '$1', $url)] ?? [];

            return $listings instanceof HttpResponse ? $listings : FakeTransport::json(['locations' => array_map(static fn (string $name): array => ['name' => $name], $listings)]);
        });
    }

    /**
     * Set one page of a listing's reviews.
     *
     * @param  list<array<array-key, mixed>>  $reviews  The reviews on it.
     */
    public function page(string $listing, array $reviews, string $next = '', ?int $total = null, string $token = ''): void
    {
        $this->pages[$listing.'?'.$token] = FakeTransport::json(['reviews' => $reviews]
            + ($next === '' ? [] : ['nextPageToken' => $next])
            + ($total === null ? [] : ['totalReviewCount' => $total]));
    }

    /**
     * The page tokens each review read asked for, in order.
     *
     * @return list<string>
     */
    public function tokensRead(): array
    {
        $tokens = [];

        foreach ($this->transport->apiRequests() as $request) {
            if (str_contains($request['url'], '/reviews')) {
                $tokens[] = self::token($request['url']);
            }
        }

        return $tokens;
    }

    /**
     * The page token a request asks for; empty for the first page.
     */
    private static function token(string $url): string
    {
        return preg_match('/[?&]pageToken=([^&]*)/', $url, $match) === 1 ? $match[1] : '';
    }
}

/**
 * A review as Google's list returns it.
 *
 * @param  array<array-key, mixed>  $changes  Fields to set or replace.
 * @return array<array-key, mixed>
 */
function googleReview(string $id, array $changes = [], string $listing = 'locations/1'): array
{
    return $changes + [
        'name' => 'accounts/1/'.$listing.'/reviews/'.$id,
        'reviewId' => $id,
        'starRating' => 'FOUR',
        'comment' => 'Kind staff',
        'reviewer' => ['displayName' => 'Pat'],
        'createTime' => '2026-01-01T10:00:00.5Z',
        'updateTime' => '2026-01-02T10:00:00.123456789Z',
    ];
}

/**
 * Run the import command and give back what it printed.
 *
 * @param  array<string, bool>  $options  The command's options.
 * @param  int  $exit  The exit code expected.
 */
function runImport(array $options = [], int $exit = 0): string
{
    expect(Artisan::call('listings-management:import-reviews', $options))->toBe($exit);

    return Artisan::output();
}

function importedReview(string $id, string $location = 'locations/1'): StoredReview
{
    return app(ReviewStore::class)->find($location, $id) ?? throw new RuntimeException('No review '.$id.' is stored.');
}

function addonProvider(): ServiceProvider
{
    $provider = app()->getProvider(ServiceProvider::class);

    return $provider instanceof ServiceProvider ? $provider : throw new RuntimeException('The add-on is not registered.');
}

function reviewImport(): ReviewImport
{
    return app(ReviewImport::class);
}

/** @return list<array<array-key, mixed>> */
function importedCounts(): array
{
    return array_map(get_object_vars(...), reviewImport()->results());
}

beforeEach(function (): void {
    Artisan::call('migrate');
    $this->travelTo('2026-03-01 12:00:00');
    $this->google = new FakeGoogle;
    $google = $this->google;

    config()->set('aether-listings-management.credentials', ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh']);
    config()->set('aether-listings-management.silos', ['uams' => ['accounts' => ['provider' => 'accounts/1', 'location' => 'accounts/2']]]);

    app()->instance(Transport::class, $google->transport);
    app()->bind(ReviewListingLookup::class, static fn (): ReviewListingLookup => new class implements ReviewListingLookup
    {
        public function entriesFor(string $location): ?array
        {
            return match ($location) {
                'accounts/1/locations/1' => ['locationEntryId' => 'entry-1', 'providerEntryId' => 'person-1'],
                'accounts/1/locations/2', 'accounts/2/locations/3' => ['locationEntryId' => 'entry-2', 'providerEntryId' => null],
                default => null,
            };
        }
    });

    // The real gateway, on a budget that records its pauses instead of sleeping
    app()->bind(ReviewsGateway::class, static fn (): ReviewsGateway => new V4ReviewsGateway(app(Client::class), $google->gateways->budget()));
});

// A mutant can stop a listing from ever finishing. These tests read a set
// number of pages, so they fail on it before a test that reads to the end can hang.
test('a read of a few pages finishes each listing and says when none is left', function (): void {
    $this->google->accounts = ['accounts/1' => ['locations/1', 'locations/2']];
    $this->google->page('locations/1', [googleReview('a')], next: 'p2', total: 2);
    $this->google->page('locations/1', [googleReview('b')], token: 'p2');
    $this->google->pages['locations/2?'] = FakeTransport::json(['error' => ['message' => 'No access']], 403);
    reviewImport()->plan();

    expect(reviewImport()->read(2, now()->toDateTimeImmutable()))->toBeTrue()
        ->and(importedCounts()[0])->toMatchArray(['status' => 'done', 'seen' => 2])
        ->and(reviewImport()->read(2, now()->toDateTimeImmutable()))->toBeFalse()
        ->and(importedCounts()[1])->toMatchArray(['status' => 'failed', 'reason' => 'Google API GET failed (403): No access'])
        ->and($this->google->tokensRead())->toBe(['', 'p2', ''])
        ->and(ReviewImportRecord::query()->pluck('page_token')->all())->toBe([null, null]);
});

test('a listing Google keeps refusing is read after the others and given up after five refusals', function (): void {
    $this->google->accounts = ['accounts/1' => ['locations/1', 'locations/2']];
    $this->google->pages['locations/1?'] = FakeTransport::json(['error' => ['message' => 'Backend error']], 500);
    $this->google->page('locations/2', [googleReview('b', listing: 'locations/2')]);
    reviewImport()->plan();
    $read = static fn (): bool => reviewImport()->read(1, now()->toDateTimeImmutable());

    expect($read)->toThrow(RateLimitedException::class)
        ->and($read())->toBeTrue()
        ->and(array_column(importedCounts(), 'status'))->toBe(['pending', 'done']);

    for ($refusals = 0; $refusals < 3; $refusals++) {
        expect($read)->toThrow(RateLimitedException::class);
    }

    expect($read())->toBeFalse()
        ->and(importedCounts()[0])->toMatchArray(['status' => 'failed', 'reason' => 'Google API GET failed (500): Backend error']);
});

test('a page that is read starts the count of refusals again', function (): void {
    $refused = FakeTransport::json(['error' => ['message' => 'Backend error']], 503);
    $this->google->accounts = ['accounts/1' => ['locations/1']];
    $this->google->pages['locations/1?'] = $refused;
    $this->google->pages['locations/1?p2'] = $refused;
    reviewImport()->plan();
    $read = static fn (): bool => reviewImport()->read(1, now()->toDateTimeImmutable());

    for ($refusals = 0; $refusals < 4; $refusals++) {
        expect($read)->toThrow(RateLimitedException::class);
    }

    $this->google->page('locations/1', [googleReview('a')], next: 'p2');

    expect($read())->toBeTrue();

    for ($refusals = 0; $refusals < 4; $refusals++) {
        expect($read)->toThrow(RateLimitedException::class);
    }

    expect(importedCounts()[0])->toMatchArray(['status' => 'pending'])
        ->and($read())->toBeFalse()
        ->and(importedCounts()[0])->toMatchArray(['status' => 'failed']);
});

test('a used-up daily quota is not counted against the listing', function (): void {
    $this->google->accounts = ['accounts/1' => ['locations/1']];
    $this->google->pages['locations/1?'] = FakeTransport::json(['error' => ['message' => 'Quota exceeded for requests per day']], 429);
    reviewImport()->plan();

    for ($refusals = 0; $refusals < 6; $refusals++) {
        expect(fn (): bool => reviewImport()->read(1, now()->toDateTimeImmutable()))->toThrow(RateLimitedException::class);
    }

    expect(importedCounts()[0])->toMatchArray(['status' => 'pending'])
        ->and(ReviewImportRecord::query()->value('attempts'))->toEqual(0);
});

test('a list that never ends fails the listing and drops its place', function (): void {
    $this->google->page('locations/1', [googleReview('a')], next: 'p2');
    $this->google->page('locations/1', [googleReview('b')], next: 'p2', token: 'p2');

    reviewImport()->plan();

    expect(reviewImport()->read(3, now()->toDateTimeImmutable()))->toBeFalse()
        ->and(importedCounts()[0])->toMatchArray(['status' => 'failed', 'seen' => 2])
        ->and(ReviewImportRecord::query()->value('page_token'))->toBeNull()
        ->and(ReviewImportSeenRecord::query()->count())->toBe(0);
});

test('the job reads a few pages and puts itself back while there are more', function (): void {
    foreach (range(0, 5) as $page) {
        $this->google->page('locations/1', [googleReview('r'.$page)], next: $page === 5 ? '' : 'p'.($page + 1), token: $page === 0 ? '' : 'p'.$page);
    }

    reviewImport()->plan();

    $job = (new ImportReviews)->withFakeQueueInteractions();
    $job->handle(reviewImport());
    $job->assertReleased(0);

    expect($this->google->tokensRead())->toHaveCount(5);

    $last = (new ImportReviews)->withFakeQueueInteractions();
    $last->handle(reviewImport());
    $last->assertNotReleased();

    expect(importedCounts()[0])->toMatchArray(['status' => 'done', 'seen' => 6]);
});

test('the command imports every synced listing and counts what Google counts', function (): void {
    $this->google->accounts = ['accounts/1' => ['locations/1', 'locations/9'], 'accounts/2' => ['locations/3']];
    $this->google->page('locations/1', [googleReview('a')], next: 'p2', total: 2);
    $this->google->page('locations/1', [googleReview('b', ['reviewer' => ['isAnonymous' => true], 'comment' => '', 'reviewReply' => ['comment' => 'Thanks', 'updateTime' => '2026-01-03T00:00:00Z', 'reviewReplyState' => 'REJECTED', 'policyViolation' => 'SPAM']])], token: 'p2', total: 2);
    $this->google->page('locations/3', [googleReview('c', listing: 'locations/3')], total: 1);

    expect(runImport())->toContain('Listings to import: 2. Left out as not synced: 1.', 'The import is queued.');

    $first = importedReview('a');
    $second = importedReview('b');
    $third = importedReview('c', 'locations/3');

    expect($first->rating)->toBe(4)
        ->and($first->comment)->toBe('Kind staff')
        ->and($first->reviewerName)->toBe('Pat')
        ->and($first->reviewerAnonymous)->toBeFalse()
        ->and($first->createdAt->format('Y-m-d H:i:s.u'))->toBe('2026-01-01 10:00:00.500000')
        ->and($first->updatedAt->format('Y-m-d H:i:s.u'))->toBe('2026-01-02 10:00:00.123456')
        ->and($first->locationEntryId)->toBe('entry-1')
        ->and($first->providerEntryId)->toBe('person-1')
        ->and($first->replyComment)->toBeNull()
        ->and($second->reviewerAnonymous)->toBeTrue()
        ->and($second->reviewerName)->toBeNull()
        ->and($second->comment)->toBeNull()
        ->and($second->replyComment)->toBe('Thanks')
        ->and($second->replyUpdatedAt?->format('Y-m-d'))->toBe('2026-01-03')
        ->and($second->replyState)->toBe('REJECTED')
        ->and($second->replyPolicyViolation)->toBe('SPAM')
        ->and($third->providerEntryId)->toBeNull()
        ->and($third->locationEntryId)->toBe('entry-2')
        ->and(importedCounts())->toBe([
            ['account' => 'accounts/1', 'listing' => 'locations/1', 'status' => 'done', 'seen' => 2, 'retained' => 2, 'skipped' => 0, 'unusable' => 0, 'total' => 2, 'reason' => null],
            ['account' => 'accounts/2', 'listing' => 'locations/3', 'status' => 'done', 'seen' => 1, 'retained' => 1, 'skipped' => 0, 'unusable' => 0, 'total' => 1, 'reason' => null],
        ])
        ->and(ReviewImportSeenRecord::query()->count())->toBe(0)
        ->and($this->google->tokensRead())->toBe(['', 'p2', '']);
});

test('a purged review is seen but not restored by a later run', function (): void {
    $this->google->page('locations/1', [googleReview('a')], total: 1);
    runImport();

    expect(importedCounts()[0])->toMatchArray(['seen' => 1, 'retained' => 1, 'skipped' => 0]);

    $this->travelTo('2026-04-15 12:00:00');
    expect(Artisan::call('listings-management:purge'))->toBe(0);
    runImport();

    expect(importedCounts()[0])->toMatchArray(['status' => 'done', 'seen' => 1, 'retained' => 0, 'skipped' => 1, 'total' => 1])
        ->and(app(ReviewStore::class)->find('locations/1', 'a'))->toBeNull();
});

test('an edited review keeps the earlier text as its own version', function (): void {
    $this->google->page('locations/1', [googleReview('a')]);
    runImport();

    $this->google->page('locations/1', [googleReview('a', ['comment' => 'Edited', 'updateTime' => '2026-02-01T00:00:00Z'])]);
    runImport();

    $store = app(ReviewStore::class);

    expect(array_column($store->versions('locations/1', 'a'), 'comment'))->toBe(['Kind staff', 'Edited'])
        ->and($store->find('locations/1', 'a')?->comment)->toBe('Edited');
});

test('a run cut short carries on from the saved page and stores and counts nothing twice', function (): void {
    // The second page repeats a review, as Google does when one changes between pages
    $this->google->page('locations/1', [googleReview('a')], next: 'p2', total: 2);
    $this->google->page('locations/1', [googleReview('a'), googleReview('b')], token: 'p2');

    reviewImport()->plan();

    expect(reviewImport()->read(1, now()->toDateTimeImmutable()))->toBeTrue()
        ->and(importedCounts()[0])->toMatchArray(['status' => 'pending', 'seen' => 1, 'total' => 2])
        ->and(ReviewImportRecord::query()->value('page_token'))->toBe('p2')
        ->and(ReviewImportRecord::query()->value('pages'))->toEqual(1);

    expect(runImport())->toContain('Carrying on the unfinished import.');

    expect(importedCounts()[0])->toMatchArray(['status' => 'done', 'seen' => 2, 'retained' => 2, 'total' => 2])
        ->and($this->google->tokensRead())->toBe(['', 'p2'])
        ->and(app(ReviewStore::class)->versions('locations/1', 'a'))->toHaveCount(1);
});

test('a page killed before its place moves on is read again and counted once', function (): void {
    $this->google->page('locations/1', [googleReview('a'), googleReview('b')], total: 2);
    reviewImport()->plan();

    $record = ReviewImportRecord::query()->firstOrFail();
    ReviewImportSeenRecord::query()->create(['import_id' => $record->getKey(), 'review_id' => 'a', 'outcome' => 'retained']);

    reviewImport()->read(1, now()->toDateTimeImmutable());

    expect(importedCounts()[0])->toMatchArray(['seen' => 2, 'retained' => 2]);
});

test('a refused listing is recorded with the reason and the next one is read', function (): void {
    $this->google->accounts = ['accounts/1' => ['locations/1', 'locations/2']];
    $this->google->pages['locations/1?'] = FakeTransport::json(['error' => ['message' => 'Location is not verified']], 403);
    $this->google->page('locations/2', [googleReview('b', listing: 'locations/2')], total: 5);
    $log = Log::spy();

    runImport();

    expect(importedCounts()[0])->toMatchArray(['status' => 'failed', 'seen' => 0, 'reason' => 'Google API GET failed (403): Location is not verified'])
        ->and(importedCounts()[1])->toMatchArray(['status' => 'done', 'seen' => 1, 'total' => 5]);

    $log->shouldHaveReceived('info')->with('The review import finished.', ['listings' => 2, 'seen' => 1, 'retained' => 1, 'skipped' => 0, 'unusable' => 0])->once();
    $log->shouldHaveReceived('warning')->with('The review import could not read locations/1: Google API GET failed (403): Location is not verified')->once();
    $log->shouldHaveReceived('warning')->with('The review import saw 1 reviews of locations/2, where Google counts 5.')->once();
    $log->shouldHaveReceived('warning')->twice();
});

test('a lapsed page token starts the listing again once, and a second refusal fails it', function (): void {
    $this->google->page('locations/1', [googleReview('a')], next: 'p2');
    $this->google->pages['locations/1?p2'] = FakeTransport::json(['error' => ['message' => 'Invalid page token']], 400);
    reviewImport()->plan();

    expect(reviewImport()->read(10, now()->toDateTimeImmutable()))->toBeFalse()
        ->and($this->google->tokensRead())->toBe(['', 'p2', '', 'p2'])
        ->and(importedCounts()[0])->toMatchArray(['status' => 'failed', 'seen' => 1, 'reason' => 'Google API GET failed (400): Invalid page token'])
        ->and(ReviewImportSeenRecord::query()->count())->toBe(0);
});

test('a page token that comes back again fails the listing instead of looping', function (): void {
    $this->google->page('locations/1', [googleReview('a')], next: 'p2');
    $this->google->page('locations/1', [googleReview('b')], next: 'p2', token: 'p2');

    reviewImport()->plan();

    expect(reviewImport()->read(10, now()->toDateTimeImmutable()))->toBeFalse()
        ->and(importedCounts()[0])->toMatchArray(['status' => 'failed', 'seen' => 2, 'reason' => 'Google did not end the list of reviews']);
});

test('a list of reviews that runs past the page limit fails the listing', function (int $pages, string $status): void {
    $this->google->page('locations/1', [googleReview('a')], next: 'p2');
    reviewImport()->plan();
    ReviewImportRecord::query()->update(['pages' => $pages]);

    reviewImport()->read(1, now()->toDateTimeImmutable());

    expect(importedCounts()[0]['status'])->toBe($status);
})->with([
    'the last page allowed' => [Client::MAX_PAGES - 1, 'failed'],
    'one short of it' => [Client::MAX_PAGES - 2, 'pending'],
]);

test('a review that cannot be stored is counted as unusable', function (array $changes): void {
    $this->google->page('locations/1', [googleReview('a', $changes)], total: 1);

    runImport();

    expect(importedCounts()[0])->toMatchArray(['seen' => 1, 'retained' => 0, 'unusable' => 1])
        ->and(app(ReviewStore::class)->find('locations/1', 'a'))->toBeNull();
})->with([
    'no star rating' => [['starRating' => 'STAR_RATING_UNSPECIFIED']],
    'no time' => [['createTime' => '', 'updateTime' => '']],
    'times that cannot be read' => [['createTime' => 'soon', 'updateTime' => 'later']],
    'no review id' => [['reviewId' => '', 'name' => 'accounts/1/locations/1/reviews/a']],
]);

test('a review with one time stands for both', function (array $changes): void {
    $this->google->page('locations/1', [googleReview('a', $changes)]);

    runImport();

    $review = importedReview('a');

    expect($review->createdAt->format('Y-m-d'))->toBe('2026-01-05')
        ->and($review->updatedAt->format('Y-m-d'))->toBe('2026-01-05');
})->with([
    'only the create time' => [['createTime' => '2026-01-05T00:00:00Z', 'updateTime' => '']],
    'only the update time' => [['createTime' => '', 'updateTime' => '2026-01-05T00:00:00Z']],
]);

test('an account group that is refused is named and the others are imported', function (): void {
    $this->google->accounts = ['accounts/1' => FakeTransport::json(['error' => ['message' => 'No access']], 403), 'accounts/2' => ['locations/3']];

    expect(runImport(exit: 1))->toContain(
        'The listings of accounts/1 could not be read: Google API GET failed (403): No access',
        'Listings to import: 1. Left out as not synced: 0.',
    );

    expect(importedCounts()[0])->toMatchArray(['listing' => 'locations/3', 'status' => 'done']);
});

test('each account group is read once, and an empty one is not asked for', function (): void {
    config()->set('aether-listings-management.silos', [
        'uams' => ['accounts' => ['provider' => 'accounts/1', 'location' => 'accounts/1']],
        'other' => ['brand' => 'other', 'accounts' => ['provider' => '', 'location' => 'accounts/2']],
    ]);

    reviewImport()->plan();

    $accounts = array_map(static fn (array $request): string => (string) preg_replace('#^.*/(accounts/\d+)/.*$#', '$1', $request['url']), $this->google->transport->apiRequests());

    expect($accounts)->toBe(['accounts/1', 'accounts/2']);
});

test('a listing with no name or in no synced entry is left out', function (): void {
    $this->google->accounts = ['accounts/1' => ['', 'locations/9']];
    app()->bind(ReviewListingLookup::class, static fn (): ReviewListingLookup => new class implements ReviewListingLookup
    {
        public function entriesFor(string $location): ?array
        {
            return $location === 'accounts/1/' ? ['locationEntryId' => 'entry-1', 'providerEntryId' => null] : null;
        }
    });

    expect(reviewImport()->plan())->toEqual(new Plan(0, 2, []));
});

test('with nothing to import nothing is queued', function (): void {
    $this->google->accounts = [];
    Queue::fake();

    expect(runImport())->not->toContain('The import is queued.');

    Queue::assertNothingPushed();
    expect(reviewImport()->read(1, now()->toDateTimeImmutable()))->toBeFalse();
});

test('a fresh run starts again over an unfinished one', function (): void {
    $this->google->page('locations/1', [googleReview('a')], next: 'p2');
    reviewImport()->plan();
    reviewImport()->read(1, now()->toDateTimeImmutable());
    Queue::fake();

    expect(runImport(['--fresh' => true]))->toContain('Listings to import: 1. Left out as not synced: 0.');

    Queue::assertPushed(ImportReviews::class, 1);
    expect(importedCounts()[0])->toMatchArray(['seen' => 0, 'status' => 'pending'])
        ->and(ReviewImportRecord::query()->value('page_token'))->toBeNull()
        ->and(ReviewImportSeenRecord::query()->count())->toBe(0);
});

test('a failed sign-in stops the run and keeps the last import', function (): void {
    reviewImport()->plan();
    $this->google->token = FakeTransport::json(['error' => 'invalid_grant'], 400);
    app()->forgetInstance(Client::class);

    expect(runImport(['--fresh' => true], exit: 1))->toContain('Google token exchange failed (400): invalid_grant');

    expect(importedCounts())->toHaveCount(1)
        ->and(fn (): bool => reviewImport()->read(1, now()->toDateTimeImmutable()))->toThrow('invalid_grant')
        ->and(importedCounts()[0]['status'])->toBe('pending');
});

test('the report shows each listing and queues nothing', function (): void {
    $this->google->accounts = ['accounts/1' => ['locations/1', 'locations/2']];
    $this->google->page('locations/1', [googleReview('a')], total: 3);
    $this->google->pages['locations/2?'] = FakeTransport::json(['error' => ['message' => 'No access']], 403);
    runImport();
    Queue::fake();

    $output = runImport(['--report' => true]);

    expect($output)->toMatch('/Listing +\| Status +\| Google +\| Seen +\| Retained +\| Skipped +\| Unusable +\| Note/')
        ->toMatch('#locations/1 +\| done +\| 3 +\| 1 +\| 1 +\| 0 +\| 0 +\| count differs#')
        ->toMatch('#locations/2 +\| failed +\| - +\| 0 +\| 0 +\| 0 +\| 0 +\| Google API GET failed \(403\): No access#');
    Queue::assertNothingPushed();
});

test('the command names what the site has not bound', function (string $contract): void {
    app()->offsetUnset($contract);

    expect(runImport(exit: 1))->toContain('The site has not bound '.$contract.', so nothing can be imported.');
})->with([Transport::class, ReviewListingLookup::class]);

test('a queue that runs the job at once reads to the end', function (): void {
    foreach (range(0, ImportReviews::PAGES) as $page) {
        $this->google->page('locations/1', [googleReview('r'.$page)], next: $page === ImportReviews::PAGES ? '' : 'p'.($page + 1), token: $page === 0 ? '' : 'p'.$page);
    }

    runImport();

    expect(importedCounts()[0])->toMatchArray(['status' => 'done', 'seen' => ImportReviews::PAGES + 1]);
});

test('a slowed read keeps its place and the job waits', function (string $message, int $delay, int $pauses): void {
    $this->google->page('locations/1', [googleReview('a')], next: 'p2');
    $this->google->pages['locations/1?p2'] = FakeTransport::json(['error' => ['message' => $message]], 429);
    reviewImport()->plan();
    $log = Log::spy();

    $job = (new ImportReviews)->withFakeQueueInteractions();
    $job->handle(reviewImport());
    $job->assertReleased($delay);

    expect($this->google->gateways->waits)->toHaveCount($pauses)
        ->and(ReviewImportRecord::query()->value('page_token'))->toBe('p2')
        ->and(importedCounts()[0])->toMatchArray(['status' => 'pending', 'seen' => 1])
        ->and(fn (): bool => reviewImport()->read(1, now()->toDateTimeImmutable()))->toThrow(RateLimitedException::class);

    $log->shouldHaveReceived('warning')->with('The review import is waiting: Google API GET failed (429): '.$message)->once();
    $log->shouldNotHaveReceived('info');
})->with([
    'a limit by the minute' => ['Slow down', ImportReviews::SLOW_DOWN, 3],
    'a limit by the day' => ['Quota exceeded for requests per day', ImportReviews::QUOTA_USED, 0],
]);

test('a job waits for a blocked read and keeps its pace of reads', function (): void {
    $middleware = (new ImportReviews)->middleware()[0];

    expect([ImportReviews::PAGES, ImportReviews::SLOW_DOWN, ImportReviews::QUOTA_USED])->toBe([5, 300, 3600])
        ->and($middleware->releaseAfter)->toBe(60)
        ->and($middleware->expiresAfter)->toBe(900);
});

test('the sign-in and the pace of reads last for the life of the process', function (): void {
    app()->offsetUnset(ReviewsGateway::class);
    app()->offsetUnset(Client::class);

    addonProvider()->bootAddon();

    expect(app(Client::class))->toBe(app(Client::class))
        ->and(app(ReviewsGateway::class))->toBe(app(ReviewsGateway::class))
        ->and(app(ReviewsGateway::class))->toBeInstanceOf(V4ReviewsGateway::class);
});

test('what the site has bound is left in place', function (): void {
    $client = (new Gateways)->client($this->google->transport);
    $gateway = new V4ReviewsGateway($client);
    $import = reviewImport();
    app()->instance(Client::class, $client);
    app()->instance(ReviewsGateway::class, $gateway);
    app()->instance(ReviewImport::class, $import);

    addonProvider()->bootAddon();

    expect(app(Client::class))->toBe($client)
        ->and(app(ReviewsGateway::class))->toBe($gateway)
        ->and(app(ReviewImport::class))->toBe($import);
});

test('a slowed listing read stops the run and keeps the last import', function (): void {
    reviewImport()->plan();
    $this->google->accounts = ['accounts/1' => FakeTransport::json(['error' => ['message' => 'Quota exceeded for requests per day']], 429)];

    expect(runImport(['--fresh' => true], exit: 1))->toContain('Google API GET failed (429): Quota exceeded for requests per day');

    expect(importedCounts())->toHaveCount(1);
});

test('a read that gets no answer keeps the listing and its place', function (int $status): void {
    $this->google->page('locations/1', [googleReview('a')], next: 'p2');
    $this->google->pages['locations/1?p2'] = new HttpResponse($status, '');
    reviewImport()->plan();

    expect(fn (): bool => reviewImport()->read(5, now()->toDateTimeImmutable()))->toThrow(UnavailableException::class)
        ->and(importedCounts()[0])->toMatchArray(['status' => 'pending', 'seen' => 1])
        ->and(ReviewImportRecord::query()->value('page_token'))->toBe('p2')
        ->and(ReviewImportRecord::query()->value('restarted'))->toBeFalsy();
})->with([
    'nothing sent' => [0],
    'a token Google no longer takes' => [401],
]);

test('account groups that cannot be reached or are all refused keep the last import', function (): void {
    $this->google->page('locations/1', [googleReview('a')], total: 1);
    runImport();
    $log = Log::spy();

    $this->google->accounts = ['accounts/1' => new HttpResponse(0, '')];

    expect(runImport(['--fresh' => true], exit: 1))->toContain('Google API GET failed (0)')
        ->and(importedCounts()[0])->toMatchArray(['status' => 'done', 'seen' => 1]);

    $this->google->accounts = ['accounts/1' => FakeTransport::json(['error' => ['message' => 'No access']], 403)];

    expect(runImport(['--fresh' => true], exit: 1))->toContain('Listings to import: 0.')
        ->and(importedCounts()[0])->toMatchArray(['status' => 'done', 'seen' => 1]);

    $log->shouldHaveReceived('warning')->with('The listings of accounts/1 could not be read: Google API GET failed (403): No access')->once();
});

test('a queue that runs the job at once reports a read it cannot make', function (): void {
    $this->google->page('locations/1', [googleReview('a')], next: 'p2');
    $this->google->pages['locations/1?p2'] = FakeTransport::json(['error' => ['message' => 'Quota exceeded for requests per day']], 429);

    expect(runImport(exit: 1))->toContain('Quota exceeded for requests per day')
        ->not->toContain('The import is queued.')
        ->and(importedCounts()[0])->toMatchArray(['status' => 'pending', 'seen' => 1]);

    $this->google->page('locations/1', [googleReview('b')], token: 'p2');

    expect(runImport())->toContain('Carrying on the unfinished import.', 'The import is queued.')
        ->and(importedCounts()[0])->toMatchArray(['status' => 'done', 'seen' => 2]);
});

test('a listing counts only its own reviews', function (): void {
    $this->google->page('locations/1', [googleReview('a')]);
    reviewImport()->plan();
    ReviewImportSeenRecord::query()->create(['import_id' => 999, 'review_id' => 'z', 'outcome' => 'retained']);

    reviewImport()->read(1, now()->toDateTimeImmutable());

    expect(importedCounts()[0])->toMatchArray(['seen' => 1, 'retained' => 1]);
});

test('reviews without an id are told apart by name', function (): void {
    $this->google->page('locations/1', [
        googleReview('a', ['reviewId' => '']),
        googleReview('b', ['reviewId' => '']),
    ]);
    reviewImport()->plan();

    reviewImport()->read(1, now()->toDateTimeImmutable());

    expect(importedCounts()[0])->toMatchArray(['seen' => 2, 'unusable' => 2]);
});

test('only a finished listing with a different count differs', function (string $status, ?int $total, bool $differs): void {
    expect(new ListingResult('accounts/1', 'locations/1', $status, 1, 1, 0, 0, $total, null)->differs())->toBe($differs);
})->with([
    'done, more at Google' => [ListingResult::DONE, 2, true],
    'done, the same' => [ListingResult::DONE, 1, false],
    'done, no total' => [ListingResult::DONE, null, false],
    'still pending' => [ListingResult::PENDING, 2, false],
    'failed' => [ListingResult::FAILED, 2, false],
]);

test('a listing whose count matches has an empty note', function (): void {
    $this->google->page('locations/1', [googleReview('a')], total: 1);
    runImport();

    expect(runImport(['--report' => true]))->toMatch('#locations/1 +\| done +\| 1 +\| 1 +\| 1 +\| 0 +\| 0 +\| +\|#');
});

test('a token Google turns down is exchanged again on the next call', function (): void {
    $this->google->page('locations/1', [googleReview('a')]);
    $this->google->pages['locations/1?'] = new HttpResponse(401, '');
    reviewImport()->plan();

    expect(fn (): bool => reviewImport()->read(1, now()->toDateTimeImmutable()))->toThrow(UnavailableException::class)
        ->and(fn (): bool => reviewImport()->read(1, now()->toDateTimeImmutable()))->toThrow(UnavailableException::class)
        ->and(count($this->google->transport->requests) - count($this->google->transport->apiRequests()))->toBe(2);
});

test('a fresh run that finds nothing because of a refusal does not carry the old import on', function (): void {
    $this->google->page('locations/1', [googleReview('a')], next: 'p2');
    reviewImport()->plan();
    reviewImport()->read(1, now()->toDateTimeImmutable());

    $this->google->accounts = ['accounts/1' => FakeTransport::json(['error' => ['message' => 'No access']], 403)];
    Queue::fake();

    expect(runImport(['--fresh' => true], exit: 1))->not->toContain('The import is queued.')
        ->and(importedCounts()[0])->toMatchArray(['status' => 'pending', 'seen' => 1]);
    Queue::assertNothingPushed();
});

test('a lock left behind does not stop a queue that runs the job at once', function (): void {
    $this->google->page('locations/1', [googleReview('a')]);
    $guard = (new ImportReviews)->middleware()[0];
    Cache::lock($guard->getLockKey(new ImportReviews), 900)->get();

    runImport();

    expect(importedCounts()[0])->toMatchArray(['status' => 'done', 'seen' => 1]);
});

test('a reply the import finds edited on Google adds a row to its history, and an unchanged one adds none', function (): void {
    $reply = static fn (string $text, string $at): array => ['reviewReply' => ['comment' => $text, 'updateTime' => $at, 'reviewReplyState' => 'APPROVED']];
    $this->google->page('locations/1', [googleReview('a', $reply('Thanks', '2026-01-03T00:00:00Z'))]);
    reviewImport()->plan();
    reviewImport()->read(5, now()->toDateTimeImmutable());

    $this->google->page('locations/1', [googleReview('a', $reply('Thanks, see you soon', '2026-01-04T00:00:00Z'))]);

    // Read twice, so the second read finds the reply unchanged
    reviewImport()->plan();
    reviewImport()->read(5, now()->toDateTimeImmutable());
    reviewImport()->plan();
    reviewImport()->read(5, now()->toDateTimeImmutable());

    expect(array_map(static fn (array $row): array => [$row['to'], $row['comment'], $row['by']], new ReplyHistory()->of('locations/1', 'a')))
        ->toBe([['changed', 'Thanks, see you soon', null]]);
});

test('a read that meets a send to the same review stores it and leaves the rows to the send', function (): void {
    app()->instance(ReplyChanges::class, new ReplyChanges(lockWait: 0));
    $reply = static fn (string $text, string $at): array => ['reviewReply' => ['comment' => $text, 'updateTime' => $at, 'reviewReplyState' => 'APPROVED']];
    $this->google->page('locations/1', [googleReview('a', $reply('Thanks', '2026-01-03T00:00:00Z'))]);
    reviewImport()->plan();
    reviewImport()->read(5, now()->toDateTimeImmutable());

    $this->google->page('locations/1', [googleReview('a', $reply('Thanks again', '2026-01-04T00:00:00Z'))]);
    $lock = Cache::lock(ReplyRequests::lockKey('accounts/1/locations/1/reviews/a'), 60);
    $lock->get();

    reviewImport()->plan();
    reviewImport()->read(5, now()->toDateTimeImmutable());

    $lock->release();

    expect(importedReview('a')->replyComment)->toBe('Thanks again')
        ->and(new ReplyHistory()->of('locations/1', 'a'))->toBe([]);
});
