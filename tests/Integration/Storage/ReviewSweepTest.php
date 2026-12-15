<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\V4ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\Console\SweepListingReviews;
use UAMSWeb\Aether\People\ListingsManagement\Import\ReviewMapper;
use UAMSWeb\Aether\People\ListingsManagement\Import\ReviewSweep;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Storage\CopyHash;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\PurgedCopyRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewSweepRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewSweepSeenRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

covers(ReviewSweep::class, ReviewMapper::class, SweepListingReviews::class, ServiceProvider::class, ApiException::class);

/**
 * Google as the sweep sees it: the listings of an account group, each listing's pages of
 * reviews by page token, and single reviews by id.
 */
final class SweepGoogle
{
    /** @var array<string, HttpResponse> `locations/1` and page token, joined by `?` => the page. */
    public array $pages = [];

    /** @var array<string, HttpResponse> Review id => the single review, or the refusal. */
    public array $singles = [];

    /** @var list<string> The page tokens each review list read asked for, in order. */
    public array $tokens = [];

    /** @var list<string> The single reviews asked for, in order. */
    public array $asked = [];

    /** The answer to the token exchange, or null for a good token. */
    public ?HttpResponse $token = null;

    /** The answer to listing an account group's listings, or null for the one listing. */
    public ?HttpResponse $accounts = null;

    public FakeTransport $transport;

    public Gateways $gateways;

    public function __construct()
    {
        $this->gateways = new Gateways;
        $this->transport = new FakeTransport(function (string $method, string $url): ?HttpResponse {
            if (str_contains($url, 'oauth2')) {
                return $this->token;
            }

            if (preg_match('#locations/\d+/reviews/([^/?]+)$#', $url, $match) === 1) {
                $this->asked[] = $match[1];

                return $this->singles[$match[1]] ?? FakeTransport::json(['error' => ['message' => 'Not found']], 404);
            }

            if (preg_match('#(locations/\d+)/reviews#', $url, $match) === 1) {
                $token = preg_match('/[?&]pageToken=([^&]*)/', $url, $found) === 1 ? $found[1] : '';
                $this->tokens[] = $token;

                return $this->pages[$match[1].'?'.$token] ?? FakeTransport::json([]);
            }

            return $this->accounts ?? FakeTransport::json(['locations' => [['name' => 'locations/1']]]);
        });
    }

    /**
     * Set one page of the listing's reviews.
     *
     * @param  list<array<array-key, mixed>>  $reviews  The reviews on it.
     */
    public function page(array $reviews, string $next = '', string $token = ''): void
    {
        $this->pages['locations/1?'.$token] = FakeTransport::json(['reviews' => $reviews] + ($next === '' ? [] : ['nextPageToken' => $next]));

        foreach ($reviews as $review) {
            $id = $review['reviewId'];

            if (is_string($id)) {
                $this->singles[$id] = FakeTransport::json($review);
            }
        }
    }
}

/**
 * A review as Google returns it.
 *
 * @param  array<array-key, mixed>  $changes  Fields to set or replace.
 * @return array<array-key, mixed>
 */
function sweepReview(string $id, string $updated, array $changes = []): array
{
    return $changes + [
        'name' => 'accounts/1/locations/1/reviews/'.$id,
        'reviewId' => $id,
        'starRating' => 'FOUR',
        'comment' => 'Kind staff',
        'reviewer' => ['displayName' => 'Pat'],
        'createTime' => '2026-01-01T09:00:00Z',
        'updateTime' => $updated,
    ];
}

function reviewSweep(): ReviewSweep
{
    return app(ReviewSweep::class);
}

/** Start the day's sweep and read it to the end, a page at a time so the cap is never the reason it stops. */
function sweepDay(string $day = '2026-03-01 12:00:00', int $pages = 50): void
{
    $now = new DateTimeImmutable($day);
    reviewSweep()->start($now);
    reviewSweep()->read($pages, $now);
}

/**
 * Store a review the current page lists, as a notification would have.
 */
function sweepStore(string $id): void
{
    foreach (app(ReviewsGateway::class)->page('accounts/1', 'locations/1')->reviews as $review) {
        if ($review->reviewId === $id) {
            $stored = (new ReviewMapper)->stored($review, 'locations/1', ['location_entry_id' => 'entry-1', 'provider_entry_id' => 'person-1']);

            app(ReviewStore::class)->save($stored ?? throw new RuntimeException('Unusable review.'), new DateTimeImmutable('2026-03-01'));

            return;
        }
    }

    throw new RuntimeException('Review '.$id.' is not on the page.');
}

function sweepRecord(): ReviewSweepRecord
{
    return ReviewSweepRecord::query()->firstOrFail();
}

/** @return list<array<array-key, mixed>> */
function sweepResults(): array
{
    return reviewSweep()->results();
}

beforeEach(function (): void {
    Artisan::call('migrate');
    $this->travelTo('2026-03-01 12:00:00');
    $this->google = new SweepGoogle;
    $google = $this->google;

    config()->set('aether-listings-management.credentials', ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh']);
    config()->set('aether-listings-management.silos', ['uams' => ['accounts' => ['provider' => 'accounts/1', 'location' => 'accounts/2']]]);

    app()->instance(Transport::class, $google->transport);
    app()->bind(ReviewListingLookup::class, static fn (): ReviewListingLookup => new class implements ReviewListingLookup
    {
        public function entriesFor(string $location): ?array
        {
            return $location === 'accounts/1/locations/1' ? ['locationEntryId' => 'entry-1', 'providerEntryId' => 'person-1'] : null;
        }
    });
    app()->bind(ReviewsGateway::class, static fn (): ReviewsGateway => new V4ReviewsGateway(app(Client::class), $google->gateways->budget()));
});

test('a review whose notification was missed is recovered even though a newer one is stored', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');

    // The 10:05 notification was missed and the 10:10 one stored
    $this->google->page([sweepReview('b', '2026-01-03T10:10:00Z'), sweepReview('x', '2026-01-03T10:05:00Z'), sweepReview('a', '2026-01-02T09:00:00Z')]);
    sweepStore('b');
    sweepDay('2026-03-02 12:00:00');

    $store = app(ReviewStore::class);

    expect($store->find('locations/1', 'x'))->toBeInstanceOf(StoredReview::class)
        ->and(sweepResults()[0])->toMatchArray(['status' => 'done', 'recovered' => 1, 'removed' => 0])
        ->and(count($store->versions('locations/1', 'b')))->toBe(1);
});

test('reviews tied at the checkpoint are recovered when they fall on different pages', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');
    $this->google->tokens = [];

    // Two reviews share the checkpoint's time and sit on two pages; the one older than it is never reached
    $this->google->page([sweepReview('n', '2026-01-04T09:00:00Z'), sweepReview('t1', '2026-01-02T09:00:00Z')], next: 'p2');
    $this->google->page([sweepReview('t2', '2026-01-02T09:00:00Z'), sweepReview('old', '2026-01-01T09:00:00Z')], token: 'p2');
    sweepDay('2026-03-02 12:00:00');
    $recent = array_slice($this->google->tokens, 0, 2);

    $store = app(ReviewStore::class);

    expect($recent)->toBe(['', 'p2'])
        ->and($store->find('locations/1', 'n'))->toBeInstanceOf(StoredReview::class)
        ->and($store->find('locations/1', 't1'))->toBeInstanceOf(StoredReview::class)
        ->and($store->find('locations/1', 't2'))->toBeInstanceOf(StoredReview::class)
        ->and($store->find('locations/1', 'old'))->toBeNull();
});

test('an edited review is updated and snapshotted, not duplicated', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');

    $this->google->page([sweepReview('a', '2026-01-05T09:00:00Z', ['comment' => 'Changed my mind'])]);
    sweepDay('2026-03-02 12:00:00');

    $versions = app(ReviewStore::class)->versions('locations/1', 'a');

    expect($versions)->toHaveCount(2)
        ->and(app(ReviewStore::class)->ids('locations/1'))->toBe(['a'])
        ->and(sweepResults()[0]['recovered'])->toBe(1);
});

test('a new review and a missing one that leave the count unchanged are both found, beyond the first page', function (): void {
    $this->google->page([sweepReview('keep', '2026-01-02T09:00:00Z'), sweepReview('gone', '2026-01-02T08:00:00Z')], next: 'p2');
    $this->google->page([sweepReview('deep', '2026-01-02T07:00:00Z')], token: 'p2');
    sweepDay('2026-03-01 12:00:00');

    // One review is gone from Google and another has arrived, so the total is the same
    unset($this->google->singles['gone']);
    $this->google->page([sweepReview('new', '2026-01-06T09:00:00Z'), sweepReview('keep', '2026-01-02T09:00:00Z')], next: 'p2');
    $this->google->page([sweepReview('deep', '2026-01-02T07:00:00Z')], token: 'p2');
    $this->google->asked = [];
    sweepDay('2026-03-02 12:00:00');

    $store = app(ReviewStore::class);

    expect($store->ids('locations/1'))->toBe(['deep', 'keep', 'new'])
        ->and($store->versions('locations/1', 'gone'))->toBe([])
        ->and($this->google->asked)->toBe(['gone'])
        ->and(sweepResults()[0])->toMatchArray(['status' => 'done', 'removed' => 1, 'recovered' => 1, 'inconclusive' => 0]);
});

test('a review the list lacks is kept when Google still returns it', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z'), sweepReview('b', '2026-01-02T08:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');

    // The list shifted and dropped b, but asking for b answers
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    $this->google->singles['b'] = FakeTransport::json(sweepReview('b', '2026-01-02T08:00:00Z'));
    sweepDay('2026-03-02 12:00:00');

    expect(app(ReviewStore::class)->ids('locations/1'))->toBe(['a', 'b'])
        ->and(sweepResults()[0])->toMatchArray(['removed' => 0, 'inconclusive' => 0]);
});

test('an error that does not say the review is gone deletes nothing', function (int $status): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z'), sweepReview('b', '2026-01-02T08:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');

    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    $this->google->singles['b'] = FakeTransport::json(['error' => ['message' => 'No access']], $status);
    sweepDay('2026-03-02 12:00:00');

    expect(app(ReviewStore::class)->ids('locations/1'))->toBe(['a', 'b'])
        ->and(sweepResults()[0])->toMatchArray(['status' => 'done', 'removed' => 0, 'inconclusive' => 1]);
})->with([403, 400]);

test('a sign-in Google refuses stops the sweep and deletes nothing', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z'), sweepReview('b', '2026-01-02T08:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');

    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    $this->google->singles['b'] = FakeTransport::json(['error' => ['message' => 'No access']], 401);
    $now = new DateTimeImmutable('2026-03-02 12:00:00');
    reviewSweep()->start($now);

    expect(fn (): bool => reviewSweep()->read(10, $now))->toThrow(UnavailableException::class)
        ->and(app(ReviewStore::class)->ids('locations/1'))->toBe(['a', 'b'])
        ->and(sweepResults()[0]['status'])->toBe('pending');
});

test('a failed read of the list deletes nothing and keeps the covered time', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');
    $covered = ReviewSweepRecord::query()->value('checkpoint');

    $this->google->pages['locations/1?'] = FakeTransport::json(['error' => ['message' => 'No access']], 403);
    sweepDay('2026-03-02 12:00:00');

    expect(app(ReviewStore::class)->ids('locations/1'))->toBe(['a'])
        ->and(sweepResults()[0])->toMatchArray(['status' => 'failed', 'reason' => 'Google API GET failed (403): No access'])
        ->and(ReviewSweepRecord::query()->value('checkpoint'))->toBe($covered);
});

test('a rate limit keeps the covered time and the next run carries on without duplicate snapshots', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');
    $covered = ReviewSweepRecord::query()->value('checkpoint');

    // Page one stores a new review, then page two is rate limited
    $this->google->page([sweepReview('n', '2026-01-06T09:00:00Z'), sweepReview('m', '2026-01-05T09:00:00Z')], next: 'p2');
    $this->google->pages['locations/1?p2'] = FakeTransport::json(['error' => ['message' => 'Quota exceeded for requests per day']], 429);
    $now = new DateTimeImmutable('2026-03-02 12:00:00');
    reviewSweep()->start($now);

    expect(fn (): bool => reviewSweep()->read(5, $now))->toThrow(RateLimitedException::class)
        ->and(ReviewSweepRecord::query()->value('checkpoint'))->toBe($covered);

    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')], token: 'p2');
    reviewSweep()->read(10, $now);

    $store = app(ReviewStore::class);

    expect(ReviewSweepRecord::query()->value('checkpoint'))->not->toBe($covered)
        ->and(count($store->versions('locations/1', 'n')))->toBe(1)
        ->and(count($store->versions('locations/1', 'm')))->toBe(1)
        ->and(sweepResults()[0])->toMatchArray(['status' => 'done', 'recovered' => 2]);
});

test('a page cap stops the run, reports more to do, and the next run resumes from the page it reached', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')], next: 'p2');
    $this->google->page([sweepReview('b', '2026-01-02T08:00:00Z')], token: 'p2');

    $now = new DateTimeImmutable('2026-03-01 12:00:00');
    reviewSweep()->start($now);

    expect(reviewSweep()->read(1, $now))->toBeTrue()
        ->and(ReviewSweepRecord::query()->value('checkpoint'))->toBeNull()
        ->and(ReviewSweepRecord::query()->value('recent_token'))->toBe('p2')
        ->and(reviewSweep()->read(1, $now))->toBeTrue()
        ->and(ReviewSweepRecord::query()->value('recent_done'))->toEqual(1);

    $more = true;

    while ($more) {
        $more = reviewSweep()->read(1, $now);
    }

    expect($this->google->tokens)->toBe(['', 'p2', '', 'p2'])
        ->and(sweepResults()[0]['status'])->toBe('done')
        ->and(ReviewSweepSeenRecord::query()->count())->toBe(0);
});

test('the sweep starts once a day and carries the covered time into the next day', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    $today = new DateTimeImmutable('2026-03-01 12:00:00');

    expect(reviewSweep()->start($today))->not->toBeNull()
        ->and(reviewSweep()->start($today->modify('+3 hours')))->toBeNull();

    reviewSweep()->read(50, $today);
    $covered = ReviewSweepRecord::query()->value('checkpoint');

    expect(reviewSweep()->start($today->modify('+1 day')))->not->toBeNull()
        ->and(ReviewSweepRecord::query()->value('checkpoint'))->toBe($covered)
        ->and(ReviewSweepRecord::query()->value('status'))->toBe('pending')
        ->and(ReviewSweepRecord::query()->count())->toBe(1);
});

test('a day in another zone counts by its UTC date', function (): void {
    $late = new DateTimeImmutable('2026-03-01 23:30:00-06:00');

    reviewSweep()->start($late);

    expect(ReviewSweepRecord::query()->value('cycle'))->toBe('2026-03-02');
});

test('a listing the site no longer syncs is dropped from the sweep', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');
    ReviewSweepRecord::query()->create(['account' => 'accounts/1', 'listing' => 'locations/9', 'location_entry_id' => 'x', 'cycle' => '2026-02-28']);

    sweepDay('2026-03-02 12:00:00');

    expect(ReviewSweepRecord::query()->pluck('listing')->all())->toBe(['locations/1']);
});

test('the command sweeps, reports, and names what the site has not bound', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);

    expect(Artisan::call('listings-management:sweep-reviews', ['--pages' => '20']))->toBe(0)
        ->and(Artisan::output())->toContain('Listings to sweep: 1')->toContain('The sweep is finished for today.')
        ->and(Artisan::call('listings-management:sweep-reviews', ['--report' => true]))->toBe(0)
        ->and(Artisan::output())->toMatch('#locations/1 +\| done#');

    app()->offsetUnset(ReviewListingLookup::class);

    expect(Artisan::call('listings-management:sweep-reviews'))->toBe(1)
        ->and(Artisan::output())->toContain('The site has not bound '.ReviewListingLookup::class.', so nothing can be swept.');
});

test('the sweep is scheduled hourly on a site that supplies what it needs', function (): void {
    $event = collect(app(Schedule::class)->events())->first(static fn ($event): bool => str_contains((string) $event->command, 'listings-management:sweep-reviews'));

    if (! $event instanceof Event) {
        throw new RuntimeException('The review sweep is not scheduled.');
    }

    expect($event->expression)->toBe('0 * * * *');

    app()->instance(Credentials::class, new Credentials('id', 'secret', ''));

    expect($event->filtersPass(app()))->toBeFalse();

    app()->instance(Credentials::class, new Credentials('id', 'secret', 'refresh'));

    expect($event->filtersPass(app()))->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(55);

    app()->offsetUnset(ReviewListingLookup::class);

    expect($event->filtersPass(app()))->toBeFalse();
});

test('a new day resets what the last cycle left on a listing and keeps the time it covered', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');
    $record = sweepRecord();
    $covered = $record->getAttribute('checkpoint');
    $record->forceFill([
        'account' => 'accounts/9', 'location_entry_id' => 'old-entry', 'provider_entry_id' => 'old-person', 'status' => 'failed', 'reason' => 'Old reason', 'attempts' => 3,
        'recent_done' => true, 'recent_token' => 'old', 'recent_newest' => 'old', 'recent_pages' => 4, 'removal_done' => true, 'removal_listed' => true, 'removal_token' => 'old',
        'removal_pages' => 5, 'recovered' => 6, 'removed' => 7, 'inconclusive' => 8,
    ])->save();
    ReviewSweepSeenRecord::query()->create(['sweep_id' => $record->getKey(), 'review_id' => 'z']);

    reviewSweep()->start(new DateTimeImmutable('2026-03-02 12:00:00'));
    $row = sweepRecord()->getAttributes();

    expect($row['account'])->toBe('accounts/1')
        ->and($row['location_entry_id'])->toBe('entry-1')
        ->and($row['provider_entry_id'])->toBe('person-1')
        ->and($row['cycle'])->toBe('2026-03-02')
        ->and($row['status'])->toBe('pending')
        ->and($row['reason'])->toBeNull()
        ->and($row['checkpoint'])->toBe($covered)
        ->and($row['recent_token'])->toBeNull()
        ->and($row['recent_newest'])->toBeNull()
        ->and($row['removal_token'])->toBeNull()
        ->and([$row['attempts'], $row['recent_done'], $row['recent_pages'], $row['removal_done'], $row['removal_listed'], $row['removal_pages'], $row['recovered'], $row['removed'], $row['inconclusive']])->each->toEqual(0)
        ->and(ReviewSweepSeenRecord::query()->count())->toBe(0);
});

test('a listing dropped from the sweep takes what it noted with it', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');
    $gone = ReviewSweepRecord::query()->create(['account' => 'accounts/1', 'listing' => 'locations/9', 'location_entry_id' => 'x', 'cycle' => '2026-02-28']);
    ReviewSweepSeenRecord::query()->create(['sweep_id' => $gone->getKey(), 'review_id' => 'z']);

    reviewSweep()->start(new DateTimeImmutable('2026-03-02 12:00:00'));

    expect(ReviewSweepSeenRecord::query()->count())->toBe(0)
        ->and(ReviewSweepRecord::query()->count())->toBe(1);
});

test('a read reports the sweep finished on the step that finishes it', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    $now = new DateTimeImmutable('2026-03-01 12:00:00');
    reviewSweep()->start($now);

    expect(reviewSweep()->read(1, $now))->toBeTrue()
        ->and(reviewSweep()->read(1, $now))->toBeFalse()
        ->and(reviewSweep()->read(5, $now))->toBeFalse();
});

test('the results give each listing its covered time, counts and reason', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');

    expect(sweepResults())->toBe([['listing' => 'locations/1', 'status' => 'done', 'covered_to' => '2026-01-02 09:00:00.000000', 'recovered' => 1, 'removed' => 0, 'inconclusive' => 0, 'reason' => '']]);
});

test('a read takes only the listings still pending today', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    $now = new DateTimeImmutable('2026-03-01 12:00:00');
    reviewSweep()->start($now);
    ReviewSweepRecord::query()->create(['account' => 'accounts/1', 'listing' => 'locations/2', 'location_entry_id' => 'x', 'cycle' => '2026-02-28']);
    ReviewSweepRecord::query()->create(['account' => 'accounts/1', 'listing' => 'locations/3', 'location_entry_id' => 'x', 'cycle' => '2026-03-01', 'status' => 'failed']);

    reviewSweep()->read(50, $now);

    expect(ReviewSweepRecord::query()->where('listing', '!=', 'locations/1')->pluck('recent_done')->all())->each->toEqual(0)
        ->and(count($this->google->tokens))->toBe(2);
});

test('a refusal to slow down counts against the listing unless it is the daily quota', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    $now = new DateTimeImmutable('2026-03-01 12:00:00');
    reviewSweep()->start($now);
    $this->google->pages['locations/1?'] = FakeTransport::json(['error' => ['message' => 'Quota exceeded for requests per day']], 429);

    expect(fn (): bool => reviewSweep()->read(1, $now))->toThrow(RateLimitedException::class)
        ->and(sweepRecord()->getAttribute('attempts'))->toEqual(0);

    $this->google->pages['locations/1?'] = FakeTransport::json(['error' => ['message' => 'Too many requests']], 429);

    foreach ([1, 2, 3, 4] as $attempts) {
        expect(fn (): bool => reviewSweep()->read(1, $now))->toThrow(RateLimitedException::class)
            ->and(sweepRecord()->getAttribute('attempts'))->toEqual($attempts)
            ->and(sweepRecord()->getAttribute('status'))->toBe('pending');
    }

    expect(reviewSweep()->read(1, $now))->toBeFalse()
        ->and(sweepRecord()->getAttribute('attempts'))->toEqual(ReviewSweep::MOST_REFUSALS)
        ->and(sweepResults()[0])->toMatchArray(['status' => 'failed'])
        ->and(sweepResults()[0]['reason'])->toContain('Too many requests');
});

test('the recent pass stops at the first review older than the covered time and reads nothing after it', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');
    $this->google->tokens = [];

    // The page is out of order on purpose: a review after the older one is never reached
    $this->google->page([sweepReview('n', '2026-01-06T09:00:00Z'), sweepReview('old', '2026-01-01T09:00:00Z'), sweepReview('late', '2026-01-09T09:00:00Z')], next: 'p2');
    $this->google->page([sweepReview('x', '2026-01-05T09:00:00Z')], token: 'p2');
    sweepDay('2026-03-02 12:00:00');
    $store = app(ReviewStore::class);

    expect(array_slice($this->google->tokens, 0, 2))->toBe(['', ''])
        ->and($store->find('locations/1', 'n'))->toBeInstanceOf(StoredReview::class)
        ->and($store->find('locations/1', 'old'))->toBeNull()
        ->and($store->find('locations/1', 'late'))->toBeNull()
        ->and($store->find('locations/1', 'x'))->toBeNull();
});

test('a review Google gives without a rating or a time is skipped, never stored or counted', function (): void {
    $name = 'accounts/1/locations/1/reviews/';
    $this->google->page([
        sweepReview('a', '2026-01-02T09:00:00Z'),
        ['reviewId' => 'unrated', 'name' => $name.'unrated', 'updateTime' => '2026-01-01T00:00:00Z'],
        ['reviewId' => 'timeless', 'name' => $name.'timeless', 'starRating' => 'FOUR'],
        ['reviewId' => 'bare', 'name' => $name.'bare'],
    ]);
    sweepDay('2026-03-01 12:00:00');

    expect(app(ReviewStore::class)->ids('locations/1'))->toBe(['a'])
        ->and(sweepResults()[0])->toMatchArray(['status' => 'done', 'recovered' => 1]);
});

test('a page of the recent pass leaves its place on the listing and the last page clears it', function (): void {
    $this->google->page([sweepReview('n', '2026-01-06T09:00:00Z')], next: 'p2');
    $this->google->page([sweepReview('m', '2026-01-05T09:00:00Z')], token: 'p2');

    $now = new DateTimeImmutable('2026-03-01 12:00:00');
    reviewSweep()->start($now);
    reviewSweep()->read(1, $now);

    $row = sweepRecord()->getAttributes();

    expect($row['recent_token'])->toBe('p2')
        ->and($row['recent_newest'])->toBe('2026-01-06 09:00:00.000000')
        ->and($row['recent_pages'])->toEqual(1)
        ->and($row['recovered'])->toEqual(1)
        ->and($row['recent_done'])->toEqual(0)
        ->and($row['checkpoint'])->toBeNull();

    reviewSweep()->read(1, $now);
    $row = sweepRecord()->getAttributes();

    expect($row['recent_done'])->toEqual(1)
        ->and($row['recent_token'])->toBeNull()
        ->and($row['recent_newest'])->toBeNull()
        ->and($row['recent_pages'])->toEqual(0)
        ->and($row['recovered'])->toEqual(2)
        ->and($row['checkpoint'])->toBe('2026-01-06 09:00:00.000000');
});

test('a page without a time on it leaves no newest time', function (): void {
    $this->google->page([['reviewId' => 'bare', 'name' => 'accounts/1/locations/1/reviews/bare']], next: 'p2');
    $now = new DateTimeImmutable('2026-03-01 12:00:00');
    reviewSweep()->start($now);
    reviewSweep()->read(1, $now);

    expect(sweepRecord()->getAttribute('recent_newest'))->toBeNull()
        ->and(sweepRecord()->getAttribute('recent_token'))->toBe('p2');
});

test('a listing with no reviews gets no covered time', function (): void {
    sweepDay('2026-03-01 12:00:00');

    expect(sweepRecord()->getAttribute('checkpoint'))->toBeNull()
        ->and(sweepResults()[0]['covered_to'])->toBe('');
});

test('the recent pass gives up at the page cap and not before', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')], next: 'p2');
    $this->google->page([sweepReview('b', '2026-01-02T08:00:00Z')], next: 'p3', token: 'p2');

    $now = new DateTimeImmutable('2026-03-01 12:00:00');
    reviewSweep()->start($now);
    sweepRecord()->forceFill(['recent_pages' => 998])->save();
    reviewSweep()->read(1, $now);

    expect(sweepRecord()->getAttribute('status'))->toBe('pending')
        ->and(sweepRecord()->getAttribute('recent_pages'))->toEqual(999);

    reviewSweep()->read(1, $now);

    expect(sweepResults()[0])->toMatchArray(['status' => 'failed'])
        ->and(sweepResults()[0]['reason'])->toBe('The recent reviews did not end within 1000 pages, so the covered time stays where it was');
});

test('the removal list gives up at the page cap and clears what it noted', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')], next: 'p2');
    $this->google->page([sweepReview('b', '2026-01-02T08:00:00Z')], next: 'p3', token: 'p2');

    $now = new DateTimeImmutable('2026-03-01 12:00:00');
    reviewSweep()->start($now);
    sweepRecord()->forceFill(['recent_done' => true, 'removal_pages' => 998])->save();
    reviewSweep()->read(1, $now);

    expect(sweepRecord()->getAttribute('status'))->toBe('pending')
        ->and(sweepRecord()->getAttribute('removal_pages'))->toEqual(999)
        ->and(ReviewSweepSeenRecord::query()->count())->toBe(1);

    reviewSweep()->read(1, $now);

    expect(sweepResults()[0])->toMatchArray(['status' => 'failed'])
        ->and(sweepResults()[0]['reason'])->toBe('The list of reviews did not end within 1000 pages, so no review was checked for removal')
        ->and(ReviewSweepSeenRecord::query()->count())->toBe(0);
});

test('the removal list notes each review once and keeps its place between pages', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z'), ['reviewId' => '', 'name' => 'accounts/1/locations/1/reviews/', 'starRating' => 'FOUR']], next: 'p2');
    $this->google->page([sweepReview('b', '2026-01-02T08:00:00Z')], token: 'p2');

    $now = new DateTimeImmutable('2026-03-01 12:00:00');
    reviewSweep()->start($now);
    sweepRecord()->forceFill(['recent_done' => true])->save();
    reviewSweep()->read(1, $now);
    $row = sweepRecord()->getAttributes();

    expect(ReviewSweepSeenRecord::query()->pluck('review_id')->all())->toBe(['a'])
        ->and($row['removal_token'])->toBe('p2')
        ->and($row['removal_pages'])->toEqual(1)
        ->and($row['removal_listed'])->toEqual(0);

    reviewSweep()->read(1, $now);
    $row = sweepRecord()->getAttributes();

    expect($row['removal_listed'])->toEqual(1)
        ->and($row['removal_done'])->toEqual(1)
        ->and($row['removal_token'])->toBeNull()
        ->and($row['removal_pages'])->toEqual(0);
});

test('a removal check deletes what Google says is gone, leaves what it will not say, and counts each', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z'), sweepReview('b', '2026-01-02T08:00:00Z'), sweepReview('c', '2026-01-02T07:00:00Z'), sweepReview('u', '2026-01-02T06:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');

    $this->google->page([sweepReview('d', '2026-01-10T09:00:00Z')]);
    unset($this->google->singles['a']);
    $this->google->singles['b'] = FakeTransport::json(['error' => ['message' => 'Denied']], 403);
    $this->google->singles['c'] = FakeTransport::json(sweepReview('c', '2026-01-03T00:00:00Z', ['comment' => 'Edited']));
    $this->google->singles['u'] = FakeTransport::json(['reviewId' => 'u', 'name' => 'accounts/1/locations/1/reviews/u']);
    sweepDay('2026-03-02 12:00:00');
    $urls = array_column($this->google->transport->apiRequests(), 'url');

    expect(app(ReviewStore::class)->ids('locations/1'))->toBe(['b', 'c', 'd', 'u'])
        ->and(sweepResults()[0])->toMatchArray(['status' => 'done', 'recovered' => 2, 'removed' => 1, 'inconclusive' => 1])
        ->and(count(array_filter($urls, static fn (string $url): bool => str_ends_with($url, '/accounts/1/locations/1/reviews/a'))))->toBe(1)
        ->and(app(ReviewStore::class)->find('locations/1', 'c')?->comment)->toBe('Edited');
});

test('a rate limit in the middle of the removal check keeps what it settled', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z'), sweepReview('b', '2026-01-02T08:00:00Z'), sweepReview('c', '2026-01-02T07:00:00Z')]);
    sweepDay('2026-03-01 12:00:00');

    $this->google->page([sweepReview('d', '2026-01-10T09:00:00Z')]);
    $this->google->singles['a'] = FakeTransport::json(sweepReview('a', '2026-01-03T00:00:00Z', ['comment' => 'Edited']));
    unset($this->google->singles['b']);
    $this->google->singles['c'] = FakeTransport::json(['error' => ['message' => 'Too many requests']], 429);
    $now = new DateTimeImmutable('2026-03-02 12:00:00');
    reviewSweep()->start($now);

    expect(fn (): bool => reviewSweep()->read(10, $now))->toThrow(RateLimitedException::class);

    $row = sweepRecord()->getAttributes();

    expect($row['recovered'])->toEqual(2)
        ->and($row['removed'])->toEqual(1)
        ->and($row['removal_done'])->toEqual(0);

    $this->google->singles['c'] = FakeTransport::json(sweepReview('c', '2026-01-02T07:00:00Z'));
    reviewSweep()->read(10, $now);

    expect(sweepResults()[0])->toMatchArray(['status' => 'done', 'removed' => 1]);
});

test('the command reads at least a page, says whether the sweep is finished, and reports by listing', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z')], next: 'p2');
    $this->google->page([sweepReview('b', '2026-01-02T08:00:00Z')], token: 'p2');

    expect(Artisan::call('listings-management:sweep-reviews', ['--pages' => '0']))->toBe(0)
        ->and(Artisan::output())->toContain('Listings to sweep: 1. Left out as not synced: 1.')->toContain('The sweep is not finished; the next run carries on.')
        ->and(sweepRecord()->getAttribute('recent_token'))->toBe('p2')
        ->and(sweepRecord()->getAttribute('recent_done'))->toEqual(0);

    expect(Artisan::call('listings-management:sweep-reviews', ['--pages' => '50']))->toBe(0)
        ->and(Artisan::output())->not->toContain('Listings to sweep')->toContain('The sweep is finished for today.')
        ->and(Artisan::call('listings-management:sweep-reviews', ['--report' => true]))->toBe(0);

    $output = Artisan::output();

    foreach (['Listing', 'Status', 'Covered to', 'Recovered', 'Removed', 'Inconclusive', 'Note'] as $heading) {
        expect($output)->toContain($heading);
    }
});

test('the command names an account group it could not read and fails', function (): void {
    $this->google->accounts = FakeTransport::json(['error' => ['message' => 'No access']], 403);

    expect(Artisan::call('listings-management:sweep-reviews'))->toBe(1)
        ->and(Artisan::output())->toContain('The listings of accounts/1 could not be read: Google API GET failed (403): No access')->toContain('The sweep is finished for today.');
});

test('the command fails with the message when Google will not sign in', function (): void {
    $this->google->token = FakeTransport::json(['error' => 'invalid_grant'], 400);

    expect(Artisan::call('listings-management:sweep-reviews'))->toBe(1)
        ->and(Artisan::output())->toContain('Google token exchange failed');
});

test('the command names each contract the site has not bound', function (string $contract): void {
    app()->offsetUnset($contract);

    expect(Artisan::call('listings-management:sweep-reviews'))->toBe(1)
        ->and(Artisan::output())->toContain('The site has not bound '.$contract.', so nothing can be swept.');
})->with([Transport::class, ReviewListingLookup::class]);

test('an exception made without arguments has no message and no status', function (): void {
    $exception = new ApiException;

    expect($exception->getMessage())->toBe('')
        ->and($exception->status)->toBe(0);
});

test('a review whose copy was purged is neither stored nor counted as recovered', function (): void {
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z'), sweepReview('p', '2026-01-02T08:00:00Z')]);
    $purged = app(ReviewsGateway::class)->page('accounts/1', 'locations/1')->reviews[1];
    $copy = (new ReviewMapper)->stored($purged, 'locations/1', ['location_entry_id' => 'entry-1', 'provider_entry_id' => 'person-1']) ?? throw new RuntimeException('Unusable review.');
    PurgedCopyRecord::query()->insertOrIgnore(['hash' => CopyHash::review($copy), 'purged_at' => '2026-01-01 00:00:00']);

    sweepDay('2026-03-01 12:00:00');

    expect(app(ReviewStore::class)->ids('locations/1'))->toBe(['a'])
        ->and(sweepResults()[0])->toMatchArray(['status' => 'done', 'recovered' => 1]);
});

test('the report option reads nothing and starts no sweep', function (): void {
    expect(Artisan::call('listings-management:sweep-reviews', ['--report' => true]))->toBe(0)
        ->and(Artisan::output())->not->toContain('Listings to sweep')
        ->and(ReviewSweepRecord::query()->count())->toBe(0)
        ->and($this->google->transport->requests)->toBe([]);
});

test('a reply the sweep finds edited on Google adds a row to its history', function (): void {
    $reply = static fn (string $text, string $at): array => ['reviewReply' => ['comment' => $text, 'updateTime' => $at, 'reviewReplyState' => 'APPROVED']];
    $this->google->page([sweepReview('a', '2026-01-02T09:00:00Z', $reply('Thanks', '2026-01-03T09:00:00Z'))]);
    sweepDay('2026-03-01 12:00:00');
    // The recent pass reaches only a review edited since it last ran, so the review is edited with its reply
    $this->google->page([sweepReview('a', '2026-01-05T09:00:00Z', $reply('Thanks, see you soon', '2026-01-05T09:30:00Z'))]);
    sweepDay('2026-03-02 12:00:00');

    expect(array_map(static fn (array $row): array => [$row['to'], $row['comment'], $row['by']], new ReplyHistory()->of('locations/1', 'a')))
        ->toBe([['changed', 'Thanks, see you soon', null]]);
});
