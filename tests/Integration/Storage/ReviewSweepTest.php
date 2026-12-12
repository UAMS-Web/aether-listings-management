<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\V4ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\Import\ReviewMapper;
use UAMSWeb\Aether\People\ListingsManagement\Import\ReviewSweep;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewSweepRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewSweepSeenRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

covers(ReviewSweep::class, ReviewMapper::class);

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

    public FakeTransport $transport;

    public Gateways $gateways;

    public function __construct()
    {
        $this->gateways = new Gateways;
        $this->transport = new FakeTransport(function (string $method, string $url): ?HttpResponse {
            if (str_contains($url, 'oauth2')) {
                return null;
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

            return FakeTransport::json(['locations' => [['name' => 'locations/1']]]);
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

    expect(Artisan::call('listings-management:sweep-reviews', ['--pages' => 20]))->toBe(0)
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

    expect($event->filtersPass(app()))->toBeTrue();
});
