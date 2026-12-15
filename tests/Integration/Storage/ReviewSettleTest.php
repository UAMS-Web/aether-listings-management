<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\V4ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\Import\ReviewImport;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyChanges;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyRequests;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewImportRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

/**
 * The fresh list read that settles two moderation states of one reply.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/ReviewSettleTest.php
 */

/**
 * A page holding one review, its reply in the given state.
 */
function repliedPage(string $state, string $replied = '2026-01-03T00:00:00.123456001Z', string $next = '', string $id = 'a'): HttpResponse
{
    return FakeTransport::json(['reviews' => [[
        'name' => 'accounts/1/locations/1/reviews/'.$id,
        'reviewId' => $id,
        'starRating' => 'FOUR',
        'createTime' => '2026-01-01T00:00:00Z',
        'updateTime' => '2026-01-02T00:00:00Z',
        'reviewReply' => ['comment' => 'Thanks', 'updateTime' => $replied, 'reviewReplyState' => $state],
    ]]] + ($next === '' ? [] : ['nextPageToken' => $next]));
}

function heldState(): ?string
{
    return app(ReviewStore::class)->find('locations/1', 'a')?->replyState;
}

/**
 * Run an import over what Google now returns.
 */
function importOnce(): void
{
    app(ReviewImport::class)->plan();

    // A few pages are more than the one listing has, so a broken read cannot run on
    app(ReviewImport::class)->read(3, now()->toDateTimeImmutable());
}

beforeEach(function (): void {
    Artisan::call('migrate');
    $this->google = new class
    {
        /** @var list<HttpResponse> What the review list answers, one call each; the last one stays. */
        public array $lists = [];

        public int $reads = 0;

        /** @var list<string> */
        public array $urls = [];
    };
    $google = $this->google;
    $gateways = new Gateways;
    $transport = new FakeTransport(function (string $method, string $url) use ($google): ?HttpResponse {
        if (str_contains($url, 'oauth2')) {
            return null;
        }

        if (str_contains($url, '/reviews')) {
            $answer = $google->lists[min($google->reads, count($google->lists) - 1)];
            $google->reads++;
            $google->urls[] = $url;

            return $answer;
        }

        return FakeTransport::json(['locations' => [['name' => 'locations/1']]]);
    });

    config()->set('aether-listings-management.credentials', ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh']);
    config()->set('aether-listings-management.silos', ['uams' => ['accounts' => ['provider' => 'accounts/1']]]);

    app()->instance(Transport::class, $transport);
    app()->bind(ReviewListingLookup::class, static fn (): ReviewListingLookup => new class implements ReviewListingLookup
    {
        public function entriesFor(string $location): array
        {
            return ['locationEntryId' => 'entry-1', 'providerEntryId' => null];
        }
    });
    app()->bind(ReviewsGateway::class, static fn (): ReviewsGateway => new V4ReviewsGateway(app(Client::class), $gateways->budget()));
});

it('applies the state of a fresh list read where two lists disagreed', function (): void {
    $this->google->lists = [repliedPage('PENDING')];
    importOnce();
    $this->google->lists = [repliedPage('APPROVED')];
    $this->google->reads = 0;
    importOnce();

    // The import read the page, then the settling read it again
    expect($this->google->reads)->toBe(2)
        ->and(heldState())->toBe('APPROVED')
        ->and(app(ReviewStore::class)->conflicts())->toBe([]);
});

it('reads further pages until it meets the review', function (): void {
    $this->google->lists = [repliedPage('PENDING')];
    importOnce();
    $this->google->lists = [repliedPage('APPROVED'), repliedPage('APPROVED', next: 'p2', id: 'other'), repliedPage('REJECTED'), repliedPage('PENDING')];
    $this->google->reads = 0;
    importOnce();

    expect($this->google->reads)->toBe(3)
        ->and(heldState())->toBe('REJECTED');
});

it('stores a reply that has changed since the disagreement', function (): void {
    $this->google->lists = [repliedPage('PENDING')];
    importOnce();
    $this->google->lists = [repliedPage('APPROVED'), repliedPage('PENDING', '2026-01-04T00:00:00Z')];
    $this->google->reads = 0;
    importOnce();

    expect(app(ReviewStore::class)->find('locations/1', 'a'))->replyState->toBe('PENDING')
        ->and(app(ReviewStore::class)->conflicts())->toBe([]);
});

it('leaves the disagreement for the next run where the fresh read fails', function (HttpResponse $failure): void {
    $this->google->lists = [repliedPage('PENDING')];
    importOnce();
    $this->google->lists = [repliedPage('APPROVED'), repliedPage('APPROVED', next: 'p2', id: 'other'), $failure];
    $this->google->reads = 0;

    try {
        importOnce();
    } catch (UnavailableException) {
        // A lost sign-in stops the run, which keeps the mark
    }

    expect(heldState())->toBe('PENDING')
        // The read refused, or cut off, is not asked again by this run
        ->and($this->google->reads)->toBe(3)
        ->and(app(ReviewStore::class)->conflicts())->toHaveCount(1);

    $this->google->lists = [repliedPage('APPROVED')];
    importOnce();

    expect(heldState())->toBe('APPROVED');
})->with([
    'refused' => [FakeTransport::json(['error' => ['message' => 'No access']], 403)],
    'sign-in lost' => [FakeTransport::json(['error' => ['message' => 'Signed out']], 401)],
    'a limit by the day' => [FakeTransport::json(['error' => ['message' => 'Quota exceeded for requests per day']], 429)],
]);

it('reads the pages again a few at a time, carrying on where it stopped', function (): void {
    $this->google->lists = [repliedPage('PENDING')];
    importOnce();
    $this->google->lists = [repliedPage('APPROVED'), repliedPage('APPROVED', next: 'p2', id: 'other'), repliedPage('APPROVED', next: 'p3', id: 'more'), repliedPage('REJECTED')];
    $this->google->reads = 0;

    app(ReviewImport::class)->plan();

    // The first page is the import's own; each later call reads one more
    expect(app(ReviewImport::class)->read(1, now()->toDateTimeImmutable()))->toBeTrue()
        ->and(app(ReviewImport::class)->read(1, now()->toDateTimeImmutable()))->toBeTrue()
        ->and(app(ReviewImport::class)->read(1, now()->toDateTimeImmutable()))->toBeTrue()
        ->and($this->google->reads)->toBe(3)
        ->and(app(ReviewImport::class)->read(1, now()->toDateTimeImmutable()))->toBeFalse()
        ->and($this->google->reads)->toBe(4)
        ->and(heldState())->toBe('REJECTED');
});

it('stops asking about a review the list no longer holds', function (string $next): void {
    $this->google->lists = [repliedPage('PENDING')];
    importOnce();
    $this->google->lists = [repliedPage('APPROVED'), repliedPage('APPROVED', next: $next, id: 'other')];
    $this->google->reads = 0;

    app(ReviewImport::class)->plan();

    expect(app(ReviewImport::class)->read(10, now()->toDateTimeImmutable()))->toBeFalse()
        ->and($this->google->reads)->toBe($next === '' ? 2 : 3)
        ->and(app(ReviewStore::class)->conflicts())->toHaveCount(1);
})->with(['the list ends' => '', 'a token handed back' => 'p2']);

it('is done with a listing whose list ends on a later page', function (): void {
    $this->google->lists = [repliedPage('PENDING')];
    importOnce();
    $this->google->lists = [repliedPage('APPROVED'), repliedPage('APPROVED', next: 'p2', id: 'other'), repliedPage('APPROVED', id: 'other')];
    $this->google->reads = 0;

    app(ReviewImport::class)->plan();

    expect(app(ReviewImport::class)->read(10, now()->toDateTimeImmutable()))->toBeFalse()
        ->and($this->google->reads)->toBe(3);
});

it('stores an edit made between the import and the fresh read', function (): void {
    $this->google->lists = [repliedPage('PENDING')];
    importOnce();
    $edited = FakeTransport::json(['reviews' => [[
        'name' => 'accounts/1/locations/1/reviews/a',
        'reviewId' => 'a',
        'starRating' => 'ONE',
        'createTime' => '2026-01-01T00:00:00Z',
        'updateTime' => '2026-01-05T00:00:00Z',
    ]]]);
    $this->google->lists = [repliedPage('APPROVED'), $edited];
    $this->google->reads = 0;
    importOnce();

    expect(app(ReviewStore::class)->find('locations/1', 'a'))->rating->toBe(1)
        ->and(app(ReviewStore::class)->conflicts())->toBe([]);
});

it('gives up a list that goes round without the review', function (): void {
    $this->google->lists = [repliedPage('PENDING')];
    importOnce();
    $this->google->lists = [repliedPage('APPROVED'), repliedPage('APPROVED', next: 'p1', id: 'other'), repliedPage('APPROVED', next: 'p2', id: 'other')];
    $this->google->reads = 0;

    app(ReviewImport::class)->plan();
    app(ReviewImport::class)->read(1, now()->toDateTimeImmutable());
    ReviewImportRecord::query()->update(['settle_pages' => Client::MAX_PAGES - 1]);

    expect(app(ReviewImport::class)->read(5, now()->toDateTimeImmutable()))->toBeFalse()
        ->and($this->google->reads)->toBe(2);
});

it('reads the account again and meets a doubted review that follows another', function (): void {
    $this->google->lists = [repliedPage('PENDING')];
    importOnce();
    $two = FakeTransport::json(['reviews' => [
        ['name' => 'accounts/1/locations/1/reviews/other', 'reviewId' => 'other', 'starRating' => 'FOUR', 'createTime' => '2026-01-01T00:00:00Z'],
        ['name' => 'accounts/1/locations/1/reviews/a', 'reviewId' => 'a', 'starRating' => 'FOUR', 'createTime' => '2026-01-01T00:00:00Z', 'updateTime' => '2026-01-02T00:00:00Z', 'reviewReply' => ['comment' => 'Thanks', 'updateTime' => '2026-01-03T00:00:00.123456001Z', 'reviewReplyState' => 'APPROVED']],
    ]]);
    $this->google->lists = [repliedPage('APPROVED'), $two];
    $this->google->reads = 0;
    importOnce();

    expect(heldState())->toBe('APPROVED')
        ->and(implode(' ', array_slice($this->google->urls, -1)))->toContain('accounts/1/locations/1/reviews');
});

it('counts the pages read again, and keeps no place for a listing it is done with', function (): void {
    $this->google->lists = [repliedPage('PENDING')];
    importOnce();
    $this->google->lists = [repliedPage('APPROVED'), repliedPage('APPROVED', next: 'p2', id: 'other'), FakeTransport::json(['error' => ['message' => 'No access']], 403)];
    $this->google->reads = 0;

    app(ReviewImport::class)->plan();
    app(ReviewImport::class)->read(2, now()->toDateTimeImmutable());

    $record = ReviewImportRecord::query()->firstOrFail();

    expect([$record->getAttribute('settle_pages'), $record->getAttribute('page_token')])->toEqual([1, 'p2']);

    app(ReviewImport::class)->read(1, now()->toDateTimeImmutable());

    expect($record->refresh()->getAttribute('page_token'))->toBeNull()
        ->and((bool) $record->getAttribute('settled'))->toBeTrue();
});

it('keeps the nanoseconds Google sends', function (): void {
    $this->google->lists = [repliedPage('PENDING', '2026-01-03T00:00:00.1234569Z')];
    importOnce();

    expect(app(ReviewStore::class)->find('locations/1', 'a'))->replyUpdatedNanos->toBe(900)->updatedNanos->toBe(0);
});

it('records the rejection a settling read applies, once', function (): void {
    $this->google->lists = [repliedPage('APPROVED')];
    importOnce();
    $this->google->lists = [repliedPage('REJECTED')];
    importOnce();
    importOnce();

    expect(heldState())->toBe('REJECTED')
        ->and(array_map(static fn (array $row): array => [$row['from'], $row['to'], $row['by']], new ReplyHistory()->of('locations/1', 'a')))
        ->toBe([['posted', 'rejected', null]]);
});

it('leaves the rows to a send to the same review that holds it while the settling read applies the state', function (): void {
    app()->instance(ReplyChanges::class, new ReplyChanges(lockWait: 0));
    $this->google->lists = [repliedPage('APPROVED')];
    importOnce();
    $this->google->lists = [repliedPage('REJECTED')];
    $lock = Cache::lock(ReplyRequests::lockKey('accounts/1/locations/1/reviews/a'), 60);
    $lock->get();
    importOnce();
    $lock->release();

    expect(heldState())->toBe('REJECTED')
        ->and(new ReplyHistory()->of('locations/1', 'a'))->toBe([]);
});
