<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\V4ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\Import\ReviewImport;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyChanges;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyMissRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

/**
 * A reply deleted in Google's own tools: the stored reply is cleared, and the history says so, once an
 * import run later than the first miss confirms the reply is still missing.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/ReplyDeletedOnGoogleTest.php
 */
covers(ReplyChanges::class, ReviewImport::class, ReplyHistory::class, ReplyMissRecord::class);

/**
 * A page holding one review, with its reply or without.
 */
function deletedPage(bool $replied): HttpResponse
{
    return FakeTransport::json(['reviews' => [[
        'name' => 'accounts/1/locations/1/reviews/a',
        'reviewId' => 'a',
        'starRating' => 'FOUR',
        'createTime' => '2026-01-01T00:00:00Z',
        'updateTime' => '2026-01-02T00:00:00Z',
    ] + ($replied ? ['reviewReply' => ['comment' => 'Thanks', 'updateTime' => '2026-01-03T00:00:00Z', 'reviewReplyState' => 'APPROVED']] : [])]]);
}

/**
 * One import run over what Google now returns.
 */
function importRun(bool $replied): void
{
    test()->google->page = deletedPage($replied);
    app(ReviewImport::class)->plan();
    app(ReviewImport::class)->read(3, now()->toDateTimeImmutable());
}

function storedReply(): ?string
{
    return app(ReviewStore::class)->find('locations/1', 'a')?->replyComment;
}

/**
 * The reply history's steps, as target state and user.
 *
 * @return list<array{string, ?string}>
 */
function deletedSteps(): array
{
    return array_map(static fn (array $row): array => [$row['to'], $row['by']], new ReplyHistory()->of('locations/1', 'a'));
}

beforeEach(function (): void {
    Artisan::call('migrate');
    $this->google = new class
    {
        public ?HttpResponse $page = null;
    };
    $google = $this->google;
    $gateways = new Gateways;
    $transport = new FakeTransport(function (string $method, string $url) use ($google): ?HttpResponse {
        if (str_contains($url, 'oauth2')) {
            return null;
        }

        if (str_contains($url, '/reviews')) {
            return $google->page;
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

afterEach(function (): void {
    Date::setTestNow();
});

it('keeps a reply the first import run misses, and clears it when a later run misses it too, with one row and no user', function (): void {
    Exceptions::fake();
    importRun(true);
    importRun(false);

    expect(storedReply())->toBe('Thanks')
        ->and(deletedSteps())->toBe([])
        ->and(ReplyMissRecord::query()->count())->toBe(1);

    importRun(false);

    expect(storedReply())->toBeNull()
        ->and(deletedSteps())->toBe([['deleted', null]])
        ->and(ReplyMissRecord::query()->count())->toBe(0);

    importRun(false);

    expect(deletedSteps())->toBe([['deleted', null]]);

    Exceptions::assertNothingReported();
});

it("records the cleared reply's text and the state it was in on the row", function (): void {
    importRun(true);
    importRun(false);
    importRun(false);

    $row = new ReplyHistory()->of('locations/1', 'a')[0];

    expect($row['comment'])->toBe('Thanks')
        ->and($row['from'])->toBe('posted')
        ->and($row['to'])->toBe('deleted');
});

it('forgets a miss when a read sees the reply again', function (): void {
    importRun(true);
    importRun(false);
    importRun(true);

    expect(ReplyMissRecord::query()->count())->toBe(0);

    importRun(false);

    expect(storedReply())->toBe('Thanks')
        ->and(deletedSteps())->toBe([]);
});

it('confirms nothing when the same run reads the review twice', function (): void {
    $store = app(ReviewStore::class);
    $held = new StoredReview('locations/1', 'a', 4, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'), 'Text', replyComment: 'Thanks', replyUpdatedAt: new DateTimeImmutable('2026-01-03'), replyState: 'APPROVED', locationEntryId: 'entry-1');
    $fresh = new StoredReview('locations/1', 'a', 4, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'), 'Text', locationEntryId: 'entry-1');
    $store->save($held, new DateTimeImmutable('2026-03-01'));
    $read = static fn (?int $run): bool => new ReplyChanges()->saved($store, 'accounts/1', $fresh, static fn (): bool => $store->save($fresh, new DateTimeImmutable('2026-03-01')), $run);

    $read(7);
    $read(7);

    expect(storedReply())->toBe('Thanks')
        ->and(ReplyMissRecord::query()->count())->toBe(1);

    $read(8);

    expect(storedReply())->toBeNull();
});

it('never notes or clears a reply on a read made without an import run', function (): void {
    $store = app(ReviewStore::class);
    $held = new StoredReview('locations/1', 'a', 4, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'), 'Text', replyComment: 'Thanks', replyUpdatedAt: new DateTimeImmutable('2026-01-03'), replyState: 'APPROVED', locationEntryId: 'entry-1');
    $fresh = new StoredReview('locations/1', 'a', 4, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'), 'Text', locationEntryId: 'entry-1');
    $store->save($held, new DateTimeImmutable('2026-03-01'));

    for ($read = 0; $read < 3; $read++) {
        new ReplyChanges()->saved($store, 'accounts/1', $fresh, static fn (): bool => $store->save($fresh, new DateTimeImmutable('2026-03-01')));
    }

    expect(storedReply())->toBe('Thanks')
        ->and(ReplyMissRecord::query()->count())->toBe(0)
        ->and(deletedSteps())->toBe([]);
});

it("clears nothing while the reply's newest history row is inside the send window, and clears it once the window has passed", function (): void {
    Date::setTestNow('2026-06-01 12:00:00');
    importRun(true);
    new ReplyHistory()->record('locations/1', 'a', 'Thanks', 'sending', 'posted', 'someone');
    importRun(false);
    importRun(false);

    expect(storedReply())->toBe('Thanks')
        ->and(ReplyMissRecord::query()->count())->toBe(1);

    Date::setTestNow(Date::parse('2026-06-01 12:00:00')->addSeconds(ReplyChanges::SEND_WINDOW_SECONDS - 1));
    importRun(false);

    expect(storedReply())->toBe('Thanks');

    Date::setTestNow(Date::parse('2026-06-01 12:00:00')->addSeconds(ReplyChanges::SEND_WINDOW_SECONDS + 1));
    importRun(false);

    expect(storedReply())->toBeNull()
        ->and(array_column(deletedSteps(), 0))->toBe(['posted', 'deleted']);
});

it('clears the reply without a row where the history is not kept', function (): void {
    importRun(true);
    Schema::drop('listings_reply_history');
    importRun(false);
    importRun(false);

    expect(storedReply())->toBeNull();
});

it('leaves the reply stored and reports nothing where the site has not migrated the notes table', function (): void {
    Exceptions::fake();
    importRun(true);
    Schema::drop('listings_reply_misses');
    importRun(false);
    importRun(false);

    expect(storedReply())->toBe('Thanks');

    Exceptions::assertNothingReported();
});

it('notes nothing and reports nothing for a review removed between the save and the read after it', function (): void {
    Exceptions::fake();
    $store = app(ReviewStore::class);
    $held = new StoredReview('locations/1', 'a', 4, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'), 'Text', replyComment: 'Thanks', replyUpdatedAt: new DateTimeImmutable('2026-01-03'), replyState: 'APPROVED', locationEntryId: 'entry-1');
    $fresh = new StoredReview('locations/1', 'a', 4, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'), 'Text', locationEntryId: 'entry-1');
    $store->save($held, new DateTimeImmutable('2026-03-01'));

    new ReplyChanges()->saved($store, 'accounts/1', $fresh, static function () use ($store): bool {
        $store->delete('locations/1', 'a');

        return true;
    }, 5);

    expect(ReplyMissRecord::query()->count())->toBe(0);

    Exceptions::assertNothingReported();
});

it('clears a reply whose newest row is exactly as old as the send window', function (): void {
    Date::setTestNow('2026-06-01 12:00:00');
    importRun(true);
    new ReplyHistory()->record('locations/1', 'a', 'Thanks', 'sending', 'posted', 'someone');
    importRun(false);

    Date::setTestNow(Date::parse('2026-06-01 12:00:00')->addSeconds(ReplyChanges::SEND_WINDOW_SECONDS));
    importRun(false);

    expect(storedReply())->toBeNull();
});

it('reports a history that cannot be written, and keeps the reply stored for the next run', function (): void {
    Exceptions::fake();
    importRun(true);
    importRun(false);
    Schema::table('listings_reply_history', static function (Blueprint $table): void {
        $table->dropColumn('to_state');
    });
    importRun(false);

    expect(storedReply())->toBe('Thanks');

    Exceptions::assertReported(QueryException::class);
});
