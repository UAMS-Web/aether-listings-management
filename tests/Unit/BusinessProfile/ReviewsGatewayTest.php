<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Review;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Reviewer;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewPage;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewReply;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\V4ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

/**
 * Reviews and replies through the v4 API, on a fake transport.
 *
 * @command  vendor/bin/pest tests/Unit/BusinessProfile/ReviewsGatewayTest.php
 */
function reviewsOn(FakeTransport $transport, ?Gateways $gateways = null): ReviewsGateway
{
    $gateways ??= new Gateways;

    return new V4ReviewsGateway($gateways->client($transport), $gateways->budget());
}

/**
 * A review resource as Google sends one.
 *
 * @return array<string, mixed>
 */
function reviewResource(string $id = 'r1'): array
{
    return [
        'name' => 'accounts/1/locations/2/reviews/'.$id,
        'reviewId' => $id,
        'reviewer' => ['displayName' => 'A Patient', 'profilePhotoUrl' => 'https://example.com/a.png'],
        'starRating' => 'FOUR',
        'comment' => 'Kind staff',
        'createTime' => '2026-01-01T10:00:00.123456789Z',
        'updateTime' => '2026-01-02T10:00:00Z',
        'reviewReply' => ['comment' => 'Thank you', 'updateTime' => '2026-01-03T10:00:00Z', 'reviewReplyState' => 'REJECTED', 'policyViolation' => 'HARASSMENT'],
    ];
}

it('reads a page of reviews with every field, and the listing totals', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['reviews' => [reviewResource()], 'totalReviewCount' => 12, 'averageRating' => 4, 'nextPageToken' => 'next']));

    $page = reviewsOn($transport)->page('accounts/1', 'locations/2');

    expect($page->reviews)->toEqual([new Review(
        'accounts/1/locations/2/reviews/r1',
        'r1',
        'locations/2',
        new Reviewer('A Patient', 'https://example.com/a.png', false),
        4,
        'Kind staff',
        '2026-01-01T10:00:00.123456789Z',
        '2026-01-02T10:00:00Z',
        new ReviewReply('Thank you', '2026-01-03T10:00:00Z', 'REJECTED', 'HARASSMENT'),
    )])
        ->and($page->totalCount)->toBe(12)
        ->and($page->averageRating)->toBe(4.0)
        ->and($page->nextPageToken)->toBe('next')
        ->and($transport->apiRequests()[0]['url'])->toBe('https://mybusiness.googleapis.com/v4/accounts/1/locations/2/reviews?pageSize=50&orderBy=updateTime+desc');
});

it('asks for the next page by its token, within the page sizes Google takes', function (int $asked, int $sent): void {
    $transport = new FakeTransport;

    reviewsOn($transport)->page('accounts/1', 'locations/2', 'next', $asked, 'rating');

    expect($transport->apiRequests()[0]['url'])->toEndWith('?pageSize='.$sent.'&orderBy=rating&pageToken=next');
})->with([[0, 1], [1, 1], [50, 50], [51, 50]]);

it('reads an empty listing, an anonymous author and a bare rating without inventing values', function (): void {
    $empty = reviewsOn(new FakeTransport)->page('accounts/1', 'locations/2');
    $bare = reviewsOn(Gateways::answering(FakeTransport::json(['name' => 'accounts/1/locations/2/reviews/r2', 'reviewer' => ['isAnonymous' => true], 'starRating' => 'STAR_RATING_UNSPECIFIED'])))->get('accounts/1/locations/2/reviews/r2');

    expect([$empty->reviews, $empty->nextPageToken, $empty->totalCount, $empty->averageRating])->toBe([[], '', null, null])
        ->and($bare->reviewer)->toEqual(new Reviewer(null, null, true))
        ->and($bare->location)->toBe('locations/2')
        ->and([$bare->rating, $bare->comment, $bare->createTime, $bare->updateTime, $bare->reply, $bare->reviewId])->toBe([null, '', null, null, null, '']);
});

it('names each star rating', function (string $name, int $stars): void {
    $review = reviewsOn(Gateways::answering(FakeTransport::json(['name' => 'accounts/1/locations/2/reviews/r1', 'starRating' => $name])))->get('accounts/1/locations/2/reviews/r1');

    expect($review->rating)->toBe($stars);
})->with([['ONE', 1], ['TWO', 2], ['THREE', 3], ['FOUR', 4], ['FIVE', 5]]);

it('keeps a fractional average', function (): void {
    $page = reviewsOn(Gateways::answering(FakeTransport::json(['averageRating' => 4.5])))->page('accounts/1', 'locations/2');

    expect($page->averageRating)->toBe(4.5);
});

it('reads the reviews of several listings in one call, naming each listing', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['locationReviews' => [['name' => 'accounts/1/locations/9', 'review' => reviewResource()]], 'nextPageToken' => 'more']));

    $page = reviewsOn($transport)->batch('accounts/1', ['locations/2', 'locations/9'], 'next', 20, 'rating desc');

    expect($page->reviews[0]->location)->toBe('locations/9')
        ->and($page->reviews[0]->comment)->toBe('Kind staff')
        ->and($page->nextPageToken)->toBe('more')
        ->and($transport->apiRequests()[0]['method'])->toBe('POST')
        ->and($transport->apiRequests()[0]['url'])->toBe('https://mybusiness.googleapis.com/v4/accounts/1/locations:batchGetReviews')
        ->and(json_decode((string) $transport->apiRequests()[0]['body'], true))->toBe(['locationNames' => ['accounts/1/locations/2', 'accounts/1/locations/9'], 'pageSize' => 20, 'orderBy' => 'rating desc', 'pageToken' => 'next']);
});

it('sends a first batch without a token, and takes up to 50 listings', function (): void {
    $transport = new FakeTransport;

    reviewsOn($transport)->batch('accounts/1', array_fill(0, 50, 'locations/2'));

    expect((string) $transport->apiRequests()[0]['body'])->not->toContain('pageToken')
        ->toContain('"pageSize":50,"orderBy":"updateTime desc"');
});

it('refuses a batch of no listings or more than 50 without a call', function (int $count): void {
    $transport = new FakeTransport;

    expect(fn (): ReviewPage => reviewsOn($transport)->batch('accounts/1', array_fill(0, $count, 'locations/2')))->toThrow(InvalidArgumentException::class, 'A batch takes 1 to 50 listings, not '.$count.'.')
        ->and($transport->requests)->toBe([]);
})->with([0, 51]);

it('posts and deletes a reply', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['comment' => 'Thank you', 'reviewReplyState' => 'PENDING']), FakeTransport::json([]));
    $gateway = reviewsOn($transport);

    $reply = $gateway->updateReply('accounts/1/locations/2/reviews/r1', 'Thank you');
    $gateway->deleteReply('accounts/1/locations/2/reviews/r1');

    expect($reply)->toEqual(new ReviewReply('Thank you', null, 'PENDING', null))
        ->and(array_column($transport->apiRequests(), 'method'))->toBe(['PUT', 'DELETE'])
        ->and(array_column($transport->apiRequests(), 'url'))->each->toBe('https://mybusiness.googleapis.com/v4/accounts/1/locations/2/reviews/r1/reply')
        ->and(json_decode((string) $transport->apiRequests()[0]['body'], true))->toBe(['comment' => 'Thank you']);
});

it('names a refusal, and does not retry it', function (): void {
    $gateways = new Gateways;
    $transport = Gateways::answering(FakeTransport::json(['error' => ['message' => 'Location is not verified']], 403));

    expect(fn (): ReviewPage => reviewsOn($transport, $gateways)->page('accounts/1', 'locations/2'))->toThrow(ApiException::class, 'Google API GET failed (403): Location is not verified')
        ->and($transport->apiRequests())->toHaveCount(1)
        ->and($gateways->waits)->toBe([]);
});

it('backs off a refused read', function (): void {
    $gateways = new Gateways;
    $transport = Gateways::answering(FakeTransport::json([], 429), FakeTransport::json(['reviews' => [reviewResource()]]));

    $page = reviewsOn($transport, $gateways)->page('accounts/1', 'locations/2');

    expect($page->reviews)->toHaveCount(1)
        ->and($gateways->waits)->toBe([5]);
});

it('retries each other read, and neither write', function (Closure $call, int $sent): void {
    $transport = Gateways::answering(FakeTransport::json([], 429));

    expect(fn () => $call(reviewsOn($transport)))->toThrow(ApiException::class)
        ->and($transport->apiRequests())->toHaveCount($sent);
})->with([
    'batch' => [fn (ReviewsGateway $gateway): ReviewPage => $gateway->batch('accounts/1', ['locations/2']), 4],
    'get' => [fn (ReviewsGateway $gateway): Review => $gateway->get('accounts/1/locations/2/reviews/r1'), 4],
    'updateReply' => [fn (ReviewsGateway $gateway): ReviewReply => $gateway->updateReply('accounts/1/locations/2/reviews/r1', 'x'), 1],
    'deleteReply' => [fn (ReviewsGateway $gateway) => $gateway->deleteReply('accounts/1/locations/2/reviews/r1'), 1],
]);

// The reads can only spend or pause the create quota by using it, so none of their code may name it
it('keeps the read path away from the create quota', function (string $class): void {
    $file = __DIR__.'/../../../src/BusinessProfile/'.$class.'.php';

    expect(php_strip_whitespace($file))->not->toContain('CreateQuota');
})->with(['V4ReviewsGateway', 'NotificationsGateway', 'PerformanceGateway', 'ReadBudget', 'Client']);

it('refuses a review that comes without its name', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['locationReviews' => [['name' => 'accounts/1/locations/9']]]));

    expect(fn (): ReviewPage => reviewsOn($transport)->batch('accounts/1', ['locations/9']))->toThrow(ApiException::class, 'a review came without its name');
});

it('names the listing of a batch entry from its review when the entry has none', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['locationReviews' => [['review' => reviewResource()]]]));

    expect(reviewsOn($transport)->batch('accounts/1', ['locations/2'])->reviews[0]->location)->toBe('locations/2');
});

it('reads one review by its name', function (): void {
    $transport = Gateways::answering(FakeTransport::json(reviewResource()));

    reviewsOn($transport)->get('accounts/1/locations/2/reviews/r1');

    expect($transport->apiRequests()[0]['method'])->toBe('GET')
        ->and($transport->apiRequests()[0]['url'])->toBe('https://mybusiness.googleapis.com/v4/accounts/1/locations/2/reviews/r1');
});

it('keeps a name that holds no listing as the location, as Google sent it', function (): void {
    $review = reviewsOn(Gateways::answering(FakeTransport::json(['name' => 'reviews-r1'])))->get('reviews-r1');

    expect($review->location)->toBe('reviews-r1');
});

it('asks for the first page after an empty token, the one a last page returns', function (): void {
    $transport = new FakeTransport;

    reviewsOn($transport)->page('accounts/1', 'locations/2', '');

    expect($transport->apiRequests()[0]['url'])->not->toContain('pageToken');
});
