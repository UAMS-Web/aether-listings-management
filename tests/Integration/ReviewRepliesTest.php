<?php

declare(strict_types=1);

use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;
use UAMSWeb\Aether\People\ListingsManagement\Access\InMemoryEntryScope;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\V4ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\WriteGate;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyAction;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyApproval;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyRequests;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyStatus;
use UAMSWeb\Aether\People\ListingsManagement\Replies\RetryReviewReply;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReviewReplies;
use UAMSWeb\Aether\People\ListingsManagement\Storage\InMemoryReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FixedRetention;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

/**
 * Posting, replacing and deleting a review's reply, and what becomes of each refusal.
 *
 * @command  vendor/bin/pest tests/Integration/ReviewRepliesTest.php
 */
covers(ReviewReplies::class, RetryReviewReply::class, ReplyStatus::class, ReplyRequests::class, WriteGate::class);

const REPLY_REVIEW = 'accounts/1/locations/2/reviews/r1';

/**
 * Run a queued retry the way the queue does: with the policy and the store from the container.
 */
function retryReply(RetryReviewReply $job, ReviewReplies $replies): void
{
    app()->bindIf(ReviewStore::class, static fn (): ReviewStore => new InMemoryReviewStore(new FixedRetention(30)));
    app()->call($job->handle(...), ['replies' => $replies]);
}

/**
 * Replies over a fake transport, with the review stored.
 *
 * @param  ?Closure(string, string, ?string): ?HttpResponse  $router
 * @param  ?Silos  $silos  The silos the write gate reads; by default one live silo on the production host that owns the review's account.
 * @return array{ReviewReplies, FakeTransport, InMemoryReviewStore}
 */
function replies(?Closure $router = null, bool $stored = true, ?Silos $silos = null): array
{
    $transport = new FakeTransport($router);
    $gateways = new Gateways;
    $store = new InMemoryReviewStore(new FixedRetention(30));

    if ($stored) {
        $store->save(new StoredReview('locations/2', 'r1', 4, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'), 'Kind staff'), new DateTimeImmutable('2026-01-05'));
    }

    return [new ReviewReplies(new V4ReviewsGateway($gateways->client($transport), $gateways->budget()), $store, new WriteGate($silos ?? replySilos('live'))), $transport, $store];
}

/**
 * One silo that owns the review's account, in a mode, on or off the production host.
 */
function replySilos(string $mode, bool $production = true): Silos
{
    return new Silos(['uams' => ['brand' => null, 'title_brand' => '', 'location_prefix' => null, 'accounts' => ['provider' => 'accounts/9', 'location' => 'accounts/1']]], ['uams' => $mode], $production);
}

/** A review list holding the reply, as Google reads it back. */
function repliedList(string $state, ?string $violation = null): HttpResponse
{
    return FakeTransport::json(['reviews' => [[
        'name' => REPLY_REVIEW,
        'reviewId' => 'r1',
        'reviewer' => ['displayName' => 'A Patient'],
        'starRating' => 'FOUR',
        'createTime' => '2026-01-01T10:00:00Z',
        'updateTime' => '2026-01-02T10:00:00Z',
        'reviewReply' => ['comment' => 'Thank you', 'updateTime' => '2026-01-06T10:00:00.123456789Z', 'reviewReplyState' => $state] + ($violation === null ? [] : ['policyViolation' => $violation]),
    ]]]);
}

/** A router answering a PUT with the reply and a list read with the given response. */
function answeringReply(HttpResponse $list): Closure
{
    return static fn (string $method, string $url): ?HttpResponse => match (true) {
        $method === 'PUT' => FakeTransport::json(['comment' => 'Thank you', 'updateTime' => '2026-01-06T10:00:00Z']),
        $method === 'GET' && str_contains($url, '/reviews') => $list,
        default => null,
    };
}

/** A router refusing a write with an error. */
function refusingReply(int $status, string $message, string $reason = ''): Closure
{
    $error = ['message' => $message] + ($reason === '' ? [] : ['details' => [['reason' => $reason]]]);

    return static fn (string $method, string $url): ?HttpResponse => in_array($method, ['PUT', 'DELETE'], true) ? FakeTransport::json(['error' => $error], $status) : null;
}

it('posts a reply, reads its state back and stores it on the review', function (): void {
    [$replies, $transport, $store] = replies(answeringReply(repliedList('PENDING')));

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    expect($result->status)->toBe(ReplyStatus::Sent)
        ->and($result->action)->toBe(ReplyAction::Post)
        ->and($result->stored)->toBeTrue()
        ->and($result->message)->toBe('Google took the reply. It is waiting for Google to review it.')
        ->and($result->status->changed())->toBeTrue()
        ->and($transport->writes())->toHaveCount(1)
        ->and($transport->writes()[0]['method'])->toBe('PUT')
        ->and($transport->writes()[0]['url'])->toBe('https://mybusiness.googleapis.com/v4/'.REPLY_REVIEW.'/reply')
        ->and($transport->writes()[0]['body'])->toBe('{"comment":"Thank you"}');

    $held = $store->find('locations/2', 'r1');
    expect($held?->replyComment)->toBe('Thank you')
        ->and($held?->replyState)->toBe('PENDING')
        ->and($held?->replyUpdatedNanos)->toBe(789)
        ->and($held?->replyUpdatedAt?->format('Y-m-d H:i:s'))->toBe('2026-01-06 10:00:00');
});

it('names no wait for a reply Google already approved', function (): void {
    [$replies] = replies(answeringReply(repliedList('APPROVED')));

    expect($replies->post(REPLY_REVIEW, 'Thank you')->message)->toBe('Google took the reply.');
});

it('stores the policy violation of a rejected reply and says it', function (): void {
    [$replies, , $store] = replies(answeringReply(repliedList('REJECTED', 'HARASSMENT')));

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    expect($result->status)->toBe(ReplyStatus::Rejected)
        ->and($result->message)->toBe('Google took the reply, then rejected it: the policy violation is HARASSMENT.')
        ->and($result->status->changed())->toBeTrue()
        ->and($store->find('locations/2', 'r1')?->replyPolicyViolation)->toBe('HARASSMENT');
});

it('says so when Google names no policy for a rejected reply', function (): void {
    [$replies] = replies(answeringReply(repliedList('REJECTED')));

    expect($replies->post(REPLY_REVIEW, 'Thank you')->message)->toBe('Google took the reply, then rejected it: no policy was named.');
});

it('edits a reply by posting again', function (): void {
    [$replies, $transport, $store] = replies(answeringReply(repliedList('APPROVED')));

    $replies->post(REPLY_REVIEW, 'First');
    $replies->post(REPLY_REVIEW, 'Second');

    expect($transport->writes())->toHaveCount(2)
        ->and($transport->writes()[1]['body'])->toBe('{"comment":"Second"}')
        ->and($store->find('locations/2', 'r1')?->replyComment)->toBe('Thank you');
});

it("takes the reply from Google's answer when the review is not on the pages read back", function (): void {
    $router = static fn (string $method, string $url): ?HttpResponse => match (true) {
        $method === 'PUT' => FakeTransport::json(['comment' => 'Thank you', 'updateTime' => '2026-01-06T10:00:00Z']),
        $method === 'GET' => FakeTransport::json(['reviews' => [['name' => 'accounts/1/locations/2/reviews/other', 'reviewId' => 'other', 'starRating' => 'FIVE', 'createTime' => '2026-01-01T10:00:00Z']], 'nextPageToken' => 'more']),
        default => null,
    };
    [$replies, $transport, $store] = replies($router);

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    $reads = array_values(array_filter($transport->apiRequests(), static fn (array $request): bool => $request['method'] === 'GET'));

    // Three pages are read, each after the token of the one before, then the answer to the write stands
    expect($reads)->toHaveCount(3)
        ->and($reads[0]['url'])->toBe('https://mybusiness.googleapis.com/v4/accounts/1/locations/2/reviews?pageSize=40&orderBy=updateTime+desc')
        ->and($reads[1]['url'])->toBe('https://mybusiness.googleapis.com/v4/accounts/1/locations/2/reviews?pageSize=40&orderBy=updateTime+desc&pageToken=more')
        ->and($reads[2]['url'])->toBe($reads[1]['url'])
        ->and($result->status)->toBe(ReplyStatus::Sent)
        ->and($result->reply?->state)->toBeNull()
        ->and($store->find('locations/2', 'r1')?->replyComment)->toBe('Thank you');
});

it('stops reading back at the last page', function (): void {
    $router = static fn (string $method): ?HttpResponse => match ($method) {
        'PUT' => FakeTransport::json(['comment' => 'Thank you']),
        'GET' => FakeTransport::json(['reviews' => []]),
        default => null,
    };
    [$replies, $transport] = replies($router);

    $replies->post(REPLY_REVIEW, 'Thank you');

    expect(array_values(array_filter($transport->apiRequests(), static fn (array $request): bool => $request['method'] === 'GET')))->toHaveCount(1);
});

it('keeps the reply Google took when the read back fails, and logs it', function (): void {
    $router = static fn (string $method): ?HttpResponse => match ($method) {
        'PUT' => FakeTransport::json(['comment' => 'Thank you', 'updateTime' => '2026-01-06T10:00:00Z']),
        'GET' => FakeTransport::json(['error' => ['message' => 'Backend error']], 403),
        default => null,
    };
    [$replies, , $store] = replies($router);
    $log = Log::spy();

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    expect($result->status)->toBe(ReplyStatus::Sent)
        ->and($store->find('locations/2', 'r1')?->replyComment)->toBe('Thank you');
    $log->shouldHaveReceived('warning')->with('The reply to locations/2/reviews/r1 was sent, but its state could not be read back: Google API GET failed (403): Backend error')->once();
});

it('gives way to the answer to the write when the read back is rate limited, after waiting only so long', function (): void {
    $router = static fn (string $method): ?HttpResponse => match ($method) {
        'PUT' => FakeTransport::json(['comment' => 'Thank you', 'updateTime' => '2026-01-06T10:00:00Z']),
        'GET' => FakeTransport::json(['error' => ['message' => 'Too many requests']], 429),
        default => null,
    };
    $transport = new FakeTransport($router);
    $gateways = new Gateways;
    $store = new InMemoryReviewStore(new FixedRetention(30));
    $store->save(new StoredReview('locations/2', 'r1', 4, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'), 'Kind staff'), new DateTimeImmutable('2026-01-05'));

    $replies = new ReviewReplies(new V4ReviewsGateway($gateways->client($transport), $gateways->budget()), $store, new WriteGate(replySilos('live')));

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    $reads = array_values(array_filter($transport->apiRequests(), static fn (array $request): bool => $request['method'] === 'GET'));

    // The first pause fits in the most a read-back waits and the second does not, so there are two tries and one pause
    expect($gateways->waits)->toBe([5])
        ->and(array_sum($gateways->waits))->toBeLessThanOrEqual(ReviewReplies::READ_BACK_MAX_WAIT)
        ->and($reads)->toHaveCount(2)
        ->and($result->status)->toBe(ReplyStatus::Sent)
        ->and($result->stored)->toBeTrue()
        ->and($store->find('locations/2', 'r1')?->replyComment)->toBe('Thank you');
});

it('starts no further page of the read back once its time is spent', function (int $elapsed, int $pages): void {
    // The read-back's budget is counted in whole seconds from its start, so a clock left running lets a slow runner
    // start it a second after `$now` and turn the exact-time case into three pages
    $now = Date::now();
    Date::setTestNow($now);
    $page = 0;
    $router = static function (string $method) use (&$page, $now, $elapsed): ?HttpResponse {
        if ($method === 'GET') {
            $page++;
            // Each page ends this long after the read-back began
            Date::setTestNow($now->copy()->addSeconds($elapsed));

            return FakeTransport::json(['reviews' => [], 'nextPageToken' => 'more']);
        }

        return $method === 'PUT' ? FakeTransport::json(['comment' => 'Thank you']) : null;
    };
    [$replies, , $store] = replies($router);

    $result = $replies->post(REPLY_REVIEW, 'Thank you');
    Date::setTestNow();

    expect($page)->toBe($pages)
        ->and($result->status)->toBe(ReplyStatus::Sent)
        ->and($store->find('locations/2', 'r1')?->replyComment)->toBe('Thank you');
})->with([
    'a second short of the time' => [29, 3],
    'exactly the time' => [30, 1],
    'a second past the time' => [31, 1],
]);

it('lets a queued retry run for less than the locks around a send live', function (): void {
    $timeout = new ReflectionClass(RetryReviewReply::class)->getAttributes(Timeout::class);

    expect($timeout)->toHaveCount(1)
        ->and($timeout[0]->newInstance()->timeout)->toBe(100)->toBe(RetryReviewReply::TIMEOUT_SECONDS)->toBeLessThan(120);
});

it('reports a reply for a review that is not stored as sent but not stored', function (): void {
    [$replies, , $store] = replies(answeringReply(repliedList('APPROVED')), stored: false);

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    expect($result->status)->toBe(ReplyStatus::Sent)
        ->and($result->stored)->toBeFalse()
        ->and($store->find('locations/2', 'r1'))->toBeNull();
});

it('refuses a reply over 4096 bytes before sending anything, naming the limit', function (): void {
    [$replies, $transport] = replies();

    $result = $replies->post(REPLY_REVIEW, str_repeat('a', 4097));

    expect($result->status)->toBe(ReplyStatus::Invalid)
        ->and($result->message)->toBe('The reply is 4097 bytes, over the 4096-byte limit Google sets.')
        ->and($result->status->changed())->toBeFalse()
        ->and($transport->requests)->toBe([]);
});

it("counts a reply's bytes rather than its characters", function (): void {
    [$replies, $transport] = replies(answeringReply(repliedList('APPROVED')));

    // 2048 two-byte letters are exactly 4096 bytes, and one more is over
    expect($replies->post(REPLY_REVIEW, str_repeat('é', 2048))->status)->toBe(ReplyStatus::Sent)
        ->and($replies->post(REPLY_REVIEW, str_repeat('é', 2049))->status)->toBe(ReplyStatus::Invalid)
        ->and($transport->writes())->toHaveCount(1);
});

it('sends a reply of exactly 4096 bytes', function (): void {
    [$replies, $transport] = replies(answeringReply(repliedList('APPROVED')));

    expect($replies->post(REPLY_REVIEW, str_repeat('a', 4096))->status)->toBe(ReplyStatus::Sent)
        ->and($transport->writes())->toHaveCount(1);
});

it('refuses an empty reply, a blank one and a name that is no review', function (string $review, string $comment, string $message): void {
    [$replies, $transport] = replies();

    $result = $replies->post($review, $comment);

    expect($result->status)->toBe(ReplyStatus::Invalid)
        ->and($result->message)->toBe($message)
        ->and($transport->requests)->toBe([]);
})->with([
    'empty' => [REPLY_REVIEW, '', 'The reply has no text.'],
    'blank' => [REPLY_REVIEW, " \n\t ", 'The reply has no text.'],
    'no review' => ['locations/2/reviews/r1', 'Thank you', 'The review "locations/2/reviews/r1" is not a Google review name like accounts/1/locations/2/reviews/3.'],
    'text before' => ['x'.REPLY_REVIEW, 'Thank you', 'The review "x'.REPLY_REVIEW.'" is not a Google review name like accounts/1/locations/2/reviews/3.'],
    'text after' => [REPLY_REVIEW.'/reply', 'Thank you', 'The review "'.REPLY_REVIEW.'/reply" is not a Google review name like accounts/1/locations/2/reviews/3.'],
    'account with letters' => ['accounts/x/locations/2/reviews/r1', 'Thank you', 'The review "accounts/x/locations/2/reviews/r1" is not a Google review name like accounts/1/locations/2/reviews/3.'],
    'location with letters' => ['accounts/1/locations/y/reviews/r1', 'Thank you', 'The review "accounts/1/locations/y/reviews/r1" is not a Google review name like accounts/1/locations/2/reviews/3.'],
    'no review id' => ['accounts/1/locations/2/reviews/', 'Thank you', 'The review "accounts/1/locations/2/reviews/" is not a Google review name like accounts/1/locations/2/reviews/3.'],
]);

it('names the listing that is not verified, and does not retry it', function (): void {
    Queue::fake();
    [$replies] = replies(refusingReply(403, 'The caller does not have permission', 'LOCATION_VERIFICATION_REQUIRED'));

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    expect($result->status)->toBe(ReplyStatus::Unverified)
        ->and($result->message)->toBe('This Business Profile is not verified (locations/2), so Google does not take replies for it. Verify the profile, then send the reply again.')
        ->and($result->retryIn)->toBeNull();
    Queue::assertNothingPushed();
});

it("reports any other refusal with Google's own words and queues nothing", function (): void {
    Queue::fake();
    [$replies] = replies(refusingReply(400, 'Request contains an invalid argument'));

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    expect($result->status)->toBe(ReplyStatus::Refused)
        ->and($result->message)->toBe('Google refused the post: Google API PUT failed (400): Request contains an invalid argument');
    Queue::assertNothingPushed();
});

it('says Google could not be reached, and queues nothing', function (): void {
    Queue::fake();
    [$replies] = replies(static fn (string $method): ?HttpResponse => $method === 'PUT' ? new HttpResponse(0, 'Could not resolve host') : null);

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    expect($result->status)->toBe(ReplyStatus::Unavailable)
        ->and($result->message)->toBe('Google could not be reached or turned the sign-in down: Google API PUT failed (0): Could not resolve host');
    Queue::assertNothingPushed();
});

it('queues a rate-limited reply again after the first backoff', function (): void {
    Queue::fake();
    [$replies] = replies(refusingReply(429, 'Too many requests'));

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    expect($result->status)->toBe(ReplyStatus::Retry)
        ->and($result->retryIn)->toBe(60)
        ->and($result->message)->toBe('Google asked to slow down, so the attempt will be retried in 60 seconds.')
        ->and($result->status->changed())->toBeFalse();
    Queue::assertPushed(RetryReviewReply::class, fn (RetryReviewReply $job): bool => $job->action === ReplyAction::Post && $job->review === REPLY_REVIEW && $job->comment === 'Thank you' && $job->attempt === 2 && $job->delay instanceof DateTimeInterface);
});

it('waits an hour after a per-day quota and longer after each later attempt', function (): void {
    expect(ReviewReplies::backoff(1))->toBe(60)
        ->and(ReviewReplies::backoff(2))->toBe(120)
        ->and(ReviewReplies::backoff(3))->toBe(300)
        ->and(ReviewReplies::backoff(4))->toBe(600)
        ->and(ReviewReplies::backoff(5))->toBe(900)
        ->and(ReviewReplies::backoff(9))->toBe(900)
        ->and(ReviewReplies::backoff(0))->toBe(60)
        ->and(ReviewReplies::backoff(1, true))->toBe(3600);

    Queue::fake();
    [$replies] = replies(refusingReply(429, 'Quota exceeded for quota metric per day'));

    expect($replies->post(REPLY_REVIEW, 'Thank you')->retryIn)->toBe(3600);
});

it('says a rate-limited change was not sent where the queue cannot hold it for later', function (string $driver): void {
    config()->set('queue.connections.replies-now', ['driver' => $driver]);
    config()->set('aether-listings-management.reviews.queue', ['connection' => 'replies-now', 'name' => null]);

    $log = Log::spy();

    [$replies] = replies(refusingReply(429, 'Too many requests'));

    $result = $replies->post(REPLY_REVIEW, 'Thank you.');

    expect($result->status)->toBe(ReplyStatus::Unavailable)
        ->and($result->retryIn)->toBeNull()
        ->and($result->message)->toBe('Google asked to slow down, and no queue here can try again later, so the post was not sent. Try again in 60 seconds.');
    $log->shouldHaveReceived('warning')->with('A rate-limited reply post needs a queue connection that stores jobs for a worker: '.REPLY_REVIEW)->once();
})->with(['sync', 'null']);

it('queues the retry on the configured connection and queue, to run after its wait', function (): void {
    Queue::fake();
    config()->set('aether-listings-management.reviews.queue', ['connection' => 'sync', 'name' => 'replies']);
    Date::setTestNow('2026-01-06 10:00:00');
    [$replies] = replies(refusingReply(429, 'Too many requests'));

    $replies->post(REPLY_REVIEW, 'Thank you');

    Queue::assertPushed(RetryReviewReply::class, fn (RetryReviewReply $job): bool => $job->connection === 'sync' && $job->queue === 'replies' && $job->delay instanceof DateTimeInterface && $job->delay->getTimestamp() === Date::now()->addSeconds(60)->getTimestamp());
    Date::setTestNow();
});

it('does not queue the same attempt again when the caller is the queued retry', function (): void {
    Queue::fake();
    [$replies] = replies(refusingReply(429, 'Too many requests'));

    $result = $replies->post(REPLY_REVIEW, 'Thank you', 3, false);

    expect($result->retryIn)->toBe(300);
    Queue::assertNothingPushed();
});

it('runs the queued retry, and queues the next one when Google still asks to wait', function (): void {
    Queue::fake();
    [$replies, $transport] = replies(refusingReply(429, 'Too many requests'));

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', 2), $replies);

    expect($transport->writes())->toHaveCount(1);
    Queue::assertPushed(RetryReviewReply::class, fn (RetryReviewReply $job): bool => $job->attempt === 3);
    Queue::assertPushed(RetryReviewReply::class, 1);
});

it('lets the queued retry finish a reply Google now takes, with nothing queued after it', function (): void {
    Queue::fake();
    [$replies, $transport, $store] = replies(answeringReply(repliedList('PENDING')));

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', 2), $replies);

    expect($transport->writes())->toHaveCount(1)
        ->and($store->find('locations/2', 'r1')?->replyComment)->toBe('Thank you');
    Queue::assertNothingPushed();
});

it('gives a reply up after the last attempt, and logs it', function (): void {
    Queue::fake();
    $log = Log::spy();
    [$replies] = replies(refusingReply(429, 'Too many requests'));

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', RetryReviewReply::MAX_ATTEMPTS), $replies);

    Queue::assertNothingPushed();
    $log->shouldHaveReceived('warning')->with('A review reply was given up after 6 rate-limited attempts: '.REPLY_REVIEW)->once();
});

it('retries a deletion as a deletion', function (): void {
    Queue::fake();
    [$replies, $transport] = replies(refusingReply(429, 'Too many requests'));

    retryReply(new RetryReviewReply(ReplyAction::Delete, REPLY_REVIEW, '', 1), $replies);

    expect($transport->writes()[0]['method'])->toBe('DELETE');
    Queue::assertPushed(RetryReviewReply::class, fn (RetryReviewReply $job): bool => $job->action === ReplyAction::Delete && $job->comment === '' && $job->attempt === 2);
    Queue::assertPushed(RetryReviewReply::class, 1);
});

it('deletes a reply and clears it from the stored review', function (): void {
    [$replies, $transport, $store] = replies(answeringReply(repliedList('APPROVED')));
    $replies->post(REPLY_REVIEW, 'Thank you');

    $result = $replies->delete(REPLY_REVIEW);

    expect($result->status)->toBe(ReplyStatus::Deleted)
        ->and($result->action)->toBe(ReplyAction::Delete)
        ->and($result->stored)->toBeTrue()
        ->and($result->message)->toBe('Google deleted the reply.')
        ->and($result->status->changed())->toBeTrue()
        ->and($transport->writes()[1]['method'])->toBe('DELETE')
        ->and($transport->writes()[1]['url'])->toBe('https://mybusiness.googleapis.com/v4/'.REPLY_REVIEW.'/reply')
        ->and($store->find('locations/2', 'r1')?->replyComment)->toBeNull();
});

it('names a refused deletion and queues a rate-limited one', function (): void {
    Queue::fake();
    [$replies] = replies(refusingReply(403, 'The caller does not have permission', 'LOCATION_VERIFICATION_REQUIRED'));
    [$limited] = replies(refusingReply(429, 'Too many requests'));

    $unverified = $replies->delete(REPLY_REVIEW);
    $retry = $limited->delete(REPLY_REVIEW);

    expect($unverified->status)->toBe(ReplyStatus::Unverified)
        ->and($unverified->action)->toBe(ReplyAction::Delete)
        ->and($retry->status)->toBe(ReplyStatus::Retry)
        ->and($retry->action)->toBe(ReplyAction::Delete);
    Queue::assertPushed(RetryReviewReply::class, 1);
});

it('refuses to delete the reply of a name that is no review', function (): void {
    [$replies, $transport] = replies();

    $result = $replies->delete('not a review');

    expect($result->status)->toBe(ReplyStatus::Invalid)
        ->and($result->action)->toBe(ReplyAction::Delete)
        ->and($transport->requests)->toBe([]);
});

it('reads a status as changing the reply only where Google changed it', function (ReplyStatus $status, bool $changed): void {
    expect($status->changed())->toBe($changed);
})->with([
    [ReplyStatus::Sent, true],
    [ReplyStatus::Deleted, true],
    [ReplyStatus::Rejected, true],
    [ReplyStatus::Invalid, false],
    [ReplyStatus::Unverified, false],
    [ReplyStatus::Retry, false],
    [ReplyStatus::Unavailable, false],
    [ReplyStatus::Refused, false],
]);

it('refuses a review name with a line break after it', function (): void {
    [$replies, $transport] = replies();

    expect($replies->post(REPLY_REVIEW."\n", 'Thank you')->status)->toBe(ReplyStatus::Invalid)
        ->and($transport->requests)->toBe([]);
});

it("keeps Google's answer when the review is listed without a reply, and when another review holds one", function (): void {
    $router = static fn (string $method): ?HttpResponse => match ($method) {
        'PUT' => FakeTransport::json(['comment' => 'Thank you', 'updateTime' => '2026-01-06T10:00:00Z']),
        'GET' => FakeTransport::json(['reviews' => [
            ['name' => REPLY_REVIEW, 'reviewId' => 'r1', 'starRating' => 'FOUR', 'createTime' => '2026-01-01T10:00:00Z'],
            ['name' => 'accounts/1/locations/2/reviews/other', 'reviewId' => 'other', 'starRating' => 'FOUR', 'createTime' => '2026-01-01T10:00:00Z', 'reviewReply' => ['comment' => 'Not ours', 'reviewReplyState' => 'REJECTED']],
        ]]),
        default => null,
    };
    [$replies, , $store] = replies($router);

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    expect($result->status)->toBe(ReplyStatus::Sent)
        ->and($result->reply?->comment)->toBe('Thank you')
        ->and($store->find('locations/2', 'r1')?->replyComment)->toBe('Thank you');
});

it('stores the nanoseconds of a reply time only where Google sends more than microseconds', function (string $time, int $nanos): void {
    $router = static fn (string $method): ?HttpResponse => match ($method) {
        'PUT' => FakeTransport::json(['comment' => 'Thank you', 'updateTime' => $time]),
        'GET' => FakeTransport::json(['reviews' => []]),
        default => null,
    };
    [$replies, , $store] = replies($router);

    $replies->post(REPLY_REVIEW, 'Thank you');

    expect($store->find('locations/2', 'r1')?->replyUpdatedNanos)->toBe($nanos);
})->with([
    'whole seconds' => ['2026-01-06T10:00:00Z', 0],
    'microseconds' => ['2026-01-06T10:00:00.123456Z', 0],
    'one more digit' => ['2026-01-06T10:00:00.1234567Z', 700],
    'two more digits' => ['2026-01-06T10:00:00.12345678Z', 780],
    'three more digits' => ['2026-01-06T10:00:00.123456789Z', 789],
]);

it('stores a reply whose time cannot be read without a time', function (): void {
    $router = static fn (string $method): ?HttpResponse => match ($method) {
        'PUT' => FakeTransport::json(['comment' => 'Thank you', 'updateTime' => 'not a time']),
        'GET' => FakeTransport::json(['reviews' => []]),
        default => null,
    };
    [$replies, , $store] = replies($router);

    $replies->post(REPLY_REVIEW, 'Thank you');

    expect($store->find('locations/2', 'r1')?->replyComment)->toBe('Thank you')
        ->and($store->find('locations/2', 'r1')?->replyUpdatedAt)->toBeNull();
});

it('queues a retry on the default connection and queue where none is configured', function (mixed $connection, mixed $name, ?string $onConnection, ?string $onQueue): void {
    Queue::fake();
    config()->set('aether-listings-management.reviews.queue', ['connection' => $connection, 'name' => $name]);
    [$replies] = replies(refusingReply(429, 'Too many requests'));

    $replies->post(REPLY_REVIEW, 'Thank you');

    Queue::assertPushed(RetryReviewReply::class, fn (RetryReviewReply $job): bool => $job->connection === $onConnection && $job->queue === $onQueue);
})->with([
    'both null' => [null, null, null, null],
    'both empty' => ['', '', null, null],
    'a connection alone' => ['sync', '', 'sync', null],
    'a queue alone' => ['', 'replies', null, 'replies'],
    'neither a text' => [['sync'], ['replies'], null, null],
]);

it('queues a rate-limited deletion again once, on the second attempt', function (): void {
    Queue::fake();
    [$replies] = replies(refusingReply(429, 'Too many requests'));

    $result = $replies->delete(REPLY_REVIEW);

    expect($result->status)->toBe(ReplyStatus::Retry)
        ->and($result->retryIn)->toBe(60);
    Queue::assertPushed(RetryReviewReply::class, fn (RetryReviewReply $job): bool => $job->action === ReplyAction::Delete && $job->comment === '' && $job->attempt === 2);
    Queue::assertPushed(RetryReviewReply::class, 1);
});

it('refuses to delete the reply of a name that is no review, naming it', function (): void {
    [$replies] = replies();

    expect($replies->delete('not a review')->message)->toBe('The review "not a review" is not a Google review name like accounts/1/locations/2/reviews/3.');
});

it('queues the last attempt and no later one', function (): void {
    Queue::fake();
    [$replies] = replies(refusingReply(429, 'Too many requests'));

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', RetryReviewReply::MAX_ATTEMPTS - 1), $replies);

    Queue::assertPushed(RetryReviewReply::class, fn (RetryReviewReply $job): bool => $job->attempt === RetryReviewReply::MAX_ATTEMPTS);
    Queue::assertPushed(RetryReviewReply::class, 1);
});

it('sends nothing to Google unless the silo that owns the account is live on the production host', function (string $mode, bool $production, string $message): void {
    [$replies, $transport] = replies(answeringReply(repliedList('PENDING')), silos: replySilos($mode, $production));

    $post = $replies->post(REPLY_REVIEW, 'Thank you');
    $delete = $replies->delete(REPLY_REVIEW);

    expect($post->status)->toBe(ReplyStatus::Blocked)
        ->and($post->action)->toBe(ReplyAction::Post)
        ->and($post->message)->toBe($message)
        ->and($post->status->changed())->toBeFalse()
        ->and($post->retryIn)->toBeNull()
        ->and($delete->status)->toBe(ReplyStatus::Blocked)
        ->and($delete->action)->toBe(ReplyAction::Delete)
        ->and($delete->message)->toBe($message)
        ->and($transport->requests)->toBe([])
        ->and($transport->writes())->toBe([]);
})->with([
    'off' => ['off', true, 'The silo uams is off, so a reply is not sent to Google.'],
    'a dry run on the production host' => ['dry-run', true, 'The silo uams is a dry run, so a reply is not sent to Google.'],
    'a dry run off the production host' => ['dry-run', false, 'This is not the production host, so a reply is not sent to Google for the silo uams.'],
    'live off the production host' => ['live', false, 'This is not the production host, so a reply is not sent to Google for the silo uams.'],
    'no mode at all' => ['', true, 'The silo uams is off, so a reply is not sent to Google.'],
]);

it('sends nothing when no silo owns the review account, or two do', function (): void {
    $orphan = new Silos([], [], true);
    $twin = ['brand' => null, 'title_brand' => '', 'location_prefix' => null, 'accounts' => ['provider' => 'accounts/9', 'location' => 'accounts/1']];
    $both = new Silos(['a' => $twin, 'b' => $twin], ['a' => 'live', 'b' => 'off'], true);
    $bothOtherWay = new Silos(['b' => $twin, 'a' => $twin], ['a' => 'live', 'b' => 'off'], true);

    [$unowned, $first] = replies(answeringReply(repliedList('PENDING')), silos: $orphan);
    [$conflict, $second] = replies(answeringReply(repliedList('PENDING')), silos: $both);
    [$reversed, $third] = replies(answeringReply(repliedList('PENDING')), silos: $bothOtherWay);

    expect($unowned->post(REPLY_REVIEW, 'Thank you')->message)->toBe('No silo is set up for accounts/1, so a reply is not sent to Google.')
        ->and($conflict->post(REPLY_REVIEW, 'Thank you')->message)->toBe('The silos a and b both claim accounts/1, so a reply is not sent to Google until one of them gives it up.')
        ->and($reversed->delete(REPLY_REVIEW)->status)->toBe(ReplyStatus::Blocked)
        ->and($first->requests)->toBe([])
        ->and($second->requests)->toBe([])
        ->and($third->requests)->toBe([]);
});

it('records what a blocked reply was, so the refusal is not silent', function (): void {
    $log = Log::spy();
    [$replies] = replies(silos: replySilos('off'));

    $replies->post(REPLY_REVIEW, 'Thank you');
    $replies->delete(REPLY_REVIEW);

    $log->shouldHaveReceived('warning')->with('A reply post for '.REPLY_REVIEW.' was not sent: The silo uams is off, so a reply is not sent to Google.')->once();
    $log->shouldHaveReceived('warning')->with('A reply delete for '.REPLY_REVIEW.' was not sent: The silo uams is off, so a reply is not sent to Google.')->once();
});

it('sends the reply for a live silo on the production host', function (): void {
    [$replies, $transport] = replies(answeringReply(repliedList('APPROVED')), silos: replySilos('live'));

    expect($replies->post(REPLY_REVIEW, 'Thank you')->status)->toBe(ReplyStatus::Sent)
        ->and($transport->writes())->toHaveCount(1);
});

it('asks again before a queued retry writes, so a silo turned off while it waited receives nothing', function (): void {
    $transport = new FakeTransport(answeringReply(repliedList('PENDING')));
    $gateways = new Gateways;
    $store = new InMemoryReviewStore(new FixedRetention(30));
    $make = static fn (string $mode): ReviewReplies => new ReviewReplies(new V4ReviewsGateway($gateways->client($transport), $gateways->budget()), $store, new WriteGate(replySilos($mode)));

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', 2), $make('off'));

    expect($transport->requests)->toBe([]);

    retryReply(new RetryReviewReply(ReplyAction::Delete, REPLY_REVIEW, '', 2), $make('dry-run'));

    expect($transport->requests)->toBe([]);

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', 2), $make('live'));

    expect($transport->writes())->toHaveCount(1);
});

it('asks the gate on the container for a queued retry', function (): void {
    app()->instance(Silos::class, replySilos('off'));
    $transport = new FakeTransport(answeringReply(repliedList('PENDING')));
    $gateways = new Gateways;
    app()->instance(ReviewReplies::class, new ReviewReplies(new V4ReviewsGateway($gateways->client($transport), $gateways->budget()), new InMemoryReviewStore(new FixedRetention(30)), app(WriteGate::class)));

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', 2), app(ReviewReplies::class));

    expect($transport->requests)->toBe([]);
});

it('is built by the container from the add-on silos, which a site that set none leaves blocked', function (): void {
    expect(app(WriteGate::class)->forReply('accounts/1')->reason)->toBe('No silo is set up for accounts/1, so a reply is not sent to Google.');
});

/**
 * A user who is no super user, found by id, holding these permissions and limited to no entries.
 *
 * @param  list<string>  $permissions
 */
function retrySender(string $id, array $permissions): void
{
    $role = new FileRole;
    $user = User::make();

    if (! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its users in files.');
    }

    $role->handle($id.'-role');
    $role->permissions(['access cp', ...$permissions]);
    Role::shouldReceive('find')->andReturn($role);
    $user->id($id);
    $user->email($id.'@example.com');
    $user->assignRole($id.'-role');
    User::partialMock()->shouldReceive('find')->with($id)->andReturn($user);
    app()->instance(EntryScope::class, new InMemoryEntryScope([$id => null]));
}

/** The review the retries are of, stored for the container. */
function retryStore(): InMemoryReviewStore
{
    $store = new InMemoryReviewStore(new FixedRetention(30));
    $store->save(new StoredReview('locations/2', 'r1', 4, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'), 'Kind staff'), new DateTimeImmutable('2026-01-05'));

    app()->instance(ReviewStore::class, $store);

    return $store;
}

it('numbers each change to a review reply, and hands the number to its queued retry with the user who asked', function (): void {
    Queue::fake();
    [$replies] = replies(refusingReply(429, 'Too many requests'));

    $replies->post(REPLY_REVIEW, 'First', by: 'sender');
    $first = queuedRetry();
    $replies->delete(REPLY_REVIEW, by: 'sender');
    $second = Queue::pushed(RetryReviewReply::class)->last();

    if (! $second instanceof RetryReviewReply) {
        throw new RuntimeException('No second retry was queued.');
    }

    expect([$first->action, $first->by, $second->action, $second->by])->toBe([ReplyAction::Post, 'sender', ReplyAction::Delete, 'sender'])
        ->and($first->request)->toBeInt()
        ->and(new ReplyRequests()->isCurrent(REPLY_REVIEW, (int) $second->request))->toBeTrue()
        ->and(new ReplyRequests()->isCurrent(REPLY_REVIEW, (int) $first->request))->toBeFalse();
});

it('sends a queued retry that is still the latest change', function (): void {
    Queue::fake();
    [$replies, $transport] = replies(answeringReply(repliedList('PENDING')));
    $request = app(ReplyRequests::class)->begin(REPLY_REVIEW);

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', 2, null, $request), $replies);

    expect($transport->writes())->toHaveCount(1)
        ->and($transport->writes()[0]['body'])->toBe('{"comment":"Thank you"}');
});

it('drops a queued reply that a replacement posted first has superseded', function (): void {
    [$replies, $transport] = replies(answeringReply(repliedList('APPROVED')));

    $request = app(ReplyRequests::class)->begin(REPLY_REVIEW);
    $replies->post(REPLY_REVIEW, 'Replacement B');
    $late = $replies->post(REPLY_REVIEW, 'Old reply A', 2, false, null, $request);

    expect($late->status)->toBe(ReplyStatus::Superseded)
        ->and($late->status->changed())->toBeFalse()
        ->and($late->message)->toBe('A later change to this reply replaced the queued post, so it was not sent.')
        ->and($transport->writes())->toHaveCount(1)
        ->and($transport->writes()[0]['body'])->toBe('{"comment":"Replacement B"}');
});

it('does not bring a deleted reply back when an earlier retry runs late', function (): void {
    $log = Log::spy();
    [$replies, $transport] = replies(static fn (string $method): ?HttpResponse => $method === 'DELETE' ? FakeTransport::json([]) : null);

    $request = app(ReplyRequests::class)->begin(REPLY_REVIEW);
    $replies->delete(REPLY_REVIEW);
    $writes = count($transport->writes());
    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Old reply A', 3, null, $request), $replies);

    expect($transport->writes())->toHaveCount($writes)
        ->and(array_column($transport->writes(), 'method'))->not->toContain('PUT');
    $log->shouldHaveReceived('warning')->with('A later change to this reply replaced the queued post, so it was not sent. '.REPLY_REVIEW)->once();
});

it('drops a queued reply for a review that is no longer stored, and says why', function (): void {
    $log = Log::spy();
    [$replies, $transport] = replies(answeringReply(repliedList('APPROVED')), false);
    $request = app(ReplyRequests::class)->begin(REPLY_REVIEW);

    $result = $replies->post(REPLY_REVIEW, 'Old reply', 2, false, null, $request);
    retryReply(new RetryReviewReply(ReplyAction::Delete, REPLY_REVIEW, '', 2, null, $request), $replies);

    expect($result->status)->toBe(ReplyStatus::Gone)
        ->and($result->message)->toBe('The review is no longer stored, because it expired or Google removed it, so the queued post was not sent.')
        ->and($transport->requests)->toBe([]);
    $log->shouldHaveReceived('warning')->with('The review is no longer stored, because it expired or Google removed it, so the queued delete was not sent. '.REPLY_REVIEW)->once();
});

it('checks the user who asked again before a queued retry sends', function (array $permissions, int $writes, bool $logged): void {
    $log = Log::spy();
    [$replies, $transport, $store] = replies(answeringReply(repliedList('APPROVED')));
    app()->instance(ReviewStore::class, $store);
    retrySender('sender', array_values(array_filter($permissions, is_string(...))));
    $request = app(ReplyRequests::class)->begin(REPLY_REVIEW);

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', 2, 'sender', $request), $replies);

    expect($transport->writes())->toHaveCount($writes);

    if ($logged) {
        $log->shouldHaveReceived('warning')->with('A queued review reply post was not sent, because the user who asked is no longer allowed to reply to it: '.REPLY_REVIEW)->once();
    } else {
        $log->shouldNotHaveReceived('warning');
    }
})->with([
    'still allowed' => [['view reviews', 'create review replies', 'send review replies'], 1, false],
    'access revoked' => [['view reviews'], 0, true],
    'no longer able to send' => [['view reviews', 'create review replies'], 0, true],
]);

it('holds a queued change to the permissions its kind takes, with approval on or off', function (bool $approval, ReplyAction $action, array $permissions, bool $refused): void {
    config()->set('aether-listings-management.reviews.approval', $approval);
    $log = Log::spy();
    [$replies, , $store] = replies(answeringReply(repliedList('APPROVED')));
    app()->instance(ReviewStore::class, $store);
    retrySender('sender', array_values(array_filter($permissions, is_string(...))));
    $request = app(ReplyRequests::class)->begin(REPLY_REVIEW);

    retryReply(new RetryReviewReply($action, REPLY_REVIEW, 'Thank you', 2, 'sender', $request), $replies);

    $refusal = 'A queued review reply '.$action->value.' was not sent, because the user who asked is no longer allowed to reply to it: '.REPLY_REVIEW;

    if ($refused) {
        $log->shouldHaveReceived('warning')->with($refusal)->once();
    } else {
        $log->shouldNotHaveReceived('warning', [$refusal]);
    }
})->with([
    'a delete by a sender, with approval on' => [true, ReplyAction::Delete, ['view reviews', 'send review replies'], true],
    'a post by a sender, with approval off' => [false, ReplyAction::Post, ['view reviews', 'send review replies'], true],
]);

it('drops a queued reply whose user no longer exists', function (): void {
    Log::spy();
    [$replies, $transport, $store] = replies(answeringReply(repliedList('APPROVED')));
    app()->instance(ReviewStore::class, $store);
    User::partialMock()->shouldReceive('find')->with('gone')->andReturn(null);
    $request = app(ReplyRequests::class)->begin(REPLY_REVIEW);

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', 2, 'gone', $request), $replies);

    expect($transport->requests)->toBe([]);
});

it('does not run two changes to one review at once, and says so', function (): void {
    [$replies, $transport, $store] = replies(answeringReply(repliedList('APPROVED')));
    $impatient = new ReviewReplies(new V4ReviewsGateway(new Gateways()->client($transport), new Gateways()->budget()), $store, new WriteGate(replySilos('live')), lockWait: 0);
    $lock = Cache::lock(ReplyRequests::lockKey(REPLY_REVIEW), 120);
    $lock->get();

    $result = $impatient->post(REPLY_REVIEW, 'Thank you');
    $lock->release();

    expect($result->status)->toBe(ReplyStatus::Busy)
        ->and($result->message)->toBe('Another change to this reply is being sent. Try again in a moment.')
        ->and($transport->requests)->toBe([])
        ->and($replies->post(REPLY_REVIEW, 'Thank you')->status)->toBe(ReplyStatus::Sent);
});

it('sends a queued retry nobody asked for by name, whatever the permissions are', function (): void {
    $log = Log::spy();
    [$replies, $transport, $store] = replies(answeringReply(repliedList('APPROVED')));
    app()->instance(ReviewStore::class, $store);
    $request = app(ReplyRequests::class)->begin(REPLY_REVIEW);

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', 2, null, $request), $replies);

    expect($transport->writes())->toHaveCount(1);
    $log->shouldNotHaveReceived('warning');
});

it('names the missing review, not the permissions, when the user who asked is set and the review is gone', function (): void {
    $log = Log::spy();
    [$replies, $transport] = replies(answeringReply(repliedList('APPROVED')), false);
    app()->instance(ReviewStore::class, new InMemoryReviewStore(new FixedRetention(30)));
    $request = app(ReplyRequests::class)->begin(REPLY_REVIEW);

    retryReply(new RetryReviewReply(ReplyAction::Post, REPLY_REVIEW, 'Thank you', 2, 'sender', $request), $replies);

    expect($transport->requests)->toBe([]);
    $log->shouldHaveReceived('warning')->with('The review is no longer stored, because it expired or Google removed it, so the queued post was not sent. '.REPLY_REVIEW)->once();
    $log->shouldNotHaveReceived('warning', ['A queued review reply post was not sent, because the user who asked is no longer allowed to reply to it: '.REPLY_REVIEW]);
});

it('sends a reply in one step while the approval lock is held, which it does not take', function (): void {
    [$replies] = replies(answeringReply(repliedList('PENDING')));
    $lock = Cache::lock('aether-listings-management:reply-approval:locations/2:r1', 120);
    $lock->get();

    $result = $replies->post(REPLY_REVIEW, 'Thank you');
    $lock->release();

    expect($result->status)->toBe(ReplyStatus::Sent);
});

/** The review tables, which a suite with reviews off does not load. */
function migrateReviews(): void
{
    Artisan::call('migrate', ['--path' => dirname(__DIR__, 2).'/database/migrations/reviews', '--realpath' => true]);
}

/**
 * The history of the review's reply, as "to (version) by".
 *
 * @return list<string>
 */
function outcomes(): array
{
    return array_map(static fn (array $row): string => $row['to'].' ('.($row['version'] ?? '-').') '.($row['by'] ?? '-'), new ReplyHistory()->of('locations/2', 'r1'));
}

/** Approve "Thank you" as version 3 of the review's reply, written by one user and approved by another. */
function approvedReply(InMemoryReviewStore $store): void
{
    migrateReviews();
    config()->set('aether-listings-management.reviews.approval', true);
    $review = $store->find('locations/2', 'r1');

    if (! $review instanceof StoredReview) {
        throw new RuntimeException('Store the review before approving a reply to it.');
    }

    $approval = new ReplyApproval;
    $approval->save($review, 'Thank you', 0, 'writer');
    $approval->submit($review, 1, 'writer', new DateTimeImmutable('2026-03-20'));
    $approval->approve($review, 2, 'other', new DateTimeImmutable('2026-03-20'));
}

/** The one retry queued, after Google asked to slow down. */
function queuedRetry(): RetryReviewReply
{
    $job = Queue::pushed(RetryReviewReply::class)->first();

    if (! $job instanceof RetryReviewReply) {
        throw new RuntimeException('No retry was queued.');
    }

    return $job;
}

it('sends the approved version on a retry and ties the outcome to it', function (): void {
    Queue::fake();
    [$limited, , $store] = replies(refusingReply(429, 'Slow down'));
    approvedReply($store);
    $limited->post(REPLY_REVIEW, 'Thank you');
    $job = queuedRetry();

    expect($job->version)->toBe(3);

    $transport = new FakeTransport(answeringReply(repliedList('APPROVED')));
    $gateways = new Gateways;
    retryReply($job, new ReviewReplies(new V4ReviewsGateway($gateways->client($transport), $gateways->budget()), $store, new WriteGate(replySilos('live'))));

    expect($transport->writes())->toHaveCount(1)
        ->and(array_slice(outcomes(), -1))->toBe(['posted (3) -']);
});

it('does not send an old retry once the approved reply has changed', function (Closure $change): void {
    Queue::fake();
    [$replies, $transport, $store] = replies(refusingReply(429, 'Slow down'));
    approvedReply($store);
    $replies->post(REPLY_REVIEW, 'Thank you');
    $change($store);

    retryReply(queuedRetry(), $replies);

    expect($transport->writes())->toHaveCount(1)
        ->and(array_slice(outcomes(), -1))->toBe(['canceled (3) -']);
})->with([
    'edited' => [static function (InMemoryReviewStore $store): void {
        new ReplyApproval()->save($store->find('locations/2', 'r1') ?? throw new RuntimeException('Gone.'), 'Thanks again', 3, 'writer');
    }],
    // The same words approved afresh are a new version, not the one the retry was asked for
    'returned and approved again' => [static function (InMemoryReviewStore $store): void {
        $review = $store->find('locations/2', 'r1') ?? throw new RuntimeException('Gone.');
        $approval = new ReplyApproval;
        $approval->reject($review, 3, 'other');
        $approval->submit($review, 4, 'writer', new DateTimeImmutable('2026-03-21'));
        $approval->approve($review, 5, 'other', new DateTimeImmutable('2026-03-21'));
    }],
]);

it('records a retry that a later change replaced as superseded, not sent', function (string $later): void {
    migrateReviews();
    Queue::fake();
    [$replies, $transport] = replies(refusingReply(429, 'Slow down'));
    $replies->post(REPLY_REVIEW, 'Old words');
    $job = queuedRetry();

    $later === 'post' ? $replies->post(REPLY_REVIEW, 'New words', queue: false) : $replies->delete(REPLY_REVIEW, queue: false);
    retryReply($job, $replies);

    $rows = new ReplyHistory()->of('locations/2', 'r1');

    expect($transport->writes())->toHaveCount(2)
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['to'])->toBe('superseded')
        ->and($rows[0]['comment'])->toBe('Old words');
})->with(['post', 'delete']);

it('runs a retry queued before the version was carried', function (): void {
    [$replies, $transport, $store] = replies(answeringReply(repliedList('APPROVED')));
    app()->instance(ReviewStore::class, $store);
    $request = app(ReplyRequests::class)->begin(REPLY_REVIEW);
    $job = new ReflectionClass(RetryReviewReply::class)->newInstanceWithoutConstructor();
    $job->__unserialize(['action' => ReplyAction::Post, 'review' => REPLY_REVIEW, 'comment' => 'Thank you', 'attempt' => 2, 'by' => null, 'request' => $request]);

    retryReply($job, $replies);

    expect($transport->writes())->toHaveCount(1);
});

it('never gives a number twice, so a cleared cache leaves every waiting retry stale', function (): void {
    $requests = new ReplyRequests;
    $first = $requests->begin(REPLY_REVIEW);
    Cache::flush();

    expect($requests->isCurrent(REPLY_REVIEW, $first))->toBeFalse()
        ->and($requests->begin(REPLY_REVIEW))->not->toBe($first)
        ->and($requests->isCurrent(REPLY_REVIEW, $first))->toBeFalse();
});

it('reads a number a store gives back as text', function (): void {
    Cache::put('listings-management:reply-request:'.sha1('locations/2/reviews/r1'), '2');

    expect(new ReplyRequests()->isCurrent(REPLY_REVIEW, 2))->toBeTrue()
        ->and(new ReplyRequests()->isCurrent(REPLY_REVIEW, 1))->toBeFalse();
});

it('lets a change that never gets its turn replace nothing', function (): void {
    migrateReviews();
    Queue::fake();
    [$replies, $transport, $store] = replies(refusingReply(429, 'Slow down'));
    $replies->post(REPLY_REVIEW, 'Old words');
    $job = queuedRetry();
    $impatient = new ReviewReplies(new V4ReviewsGateway(new Gateways()->client($transport), new Gateways()->budget()), $store, new WriteGate(replySilos('live')), lockWait: 0);
    $lock = Cache::lock(ReplyRequests::lockKey(REPLY_REVIEW), 120);
    $lock->get();

    $new = $impatient->post(REPLY_REVIEW, 'New words', by: 'ann');
    retryReply($job, $impatient);
    $lock->release();

    expect($new->status)->toBe(ReplyStatus::Busy)
        ->and($new->retryIn)->toBeNull()
        ->and(outcomes())->toBe(['canceled (-) ann'])
        // The retry that found the lock taken waits for another turn, and is still the change to make
        ->and(Queue::pushed(RetryReviewReply::class))->toHaveCount(2)
        ->and(new ReplyRequests()->isCurrent(REPLY_REVIEW, (int) $job->request))->toBeTrue();
});

it('records the send before reading it back, and leaves a later change its outcome', function (): void {
    migrateReviews();
    $seen = [];
    [$replies, , $store] = replies(static function (string $method, string $url) use (&$seen): ?HttpResponse {
        if ($method === 'PUT') {
            return FakeTransport::json(['comment' => 'Thank you', 'updateTime' => '2026-01-06T10:00:00Z']);
        }

        if ($method !== 'GET' || ! str_contains($url, '/reviews')) {
            return null;
        }

        // What is recorded while the read is still out, after which a later change reaches Google
        $seen = outcomes();
        $later = new ReplyRequests;
        $later->wrote(REPLY_REVIEW, $later->begin(REPLY_REVIEW));

        return repliedList('REJECTED');
    });

    $result = $replies->post(REPLY_REVIEW, 'Thank you');

    expect($seen)->toBe(['posted (-) -'])
        ->and(outcomes())->toBe(['posted (-) -', 'rejected (-) -'])
        ->and($result->stored)->toBeFalse()
        ->and($store->find('locations/2', 'r1')?->replyComment)->toBeNull();
});

it('lets a change that waits out the approval lock, or is not approved, replace nothing', function (): void {
    Queue::fake();
    [$limited, $transport, $store] = replies(refusingReply(429, 'Slow down'));
    approvedReply($store);
    $limited->post(REPLY_REVIEW, 'Thank you');
    $job = queuedRetry();
    $lock = Cache::lock('aether-listings-management:reply-approval:locations/2:r1', 120);
    $lock->get();

    $impatient = new ReviewReplies(new V4ReviewsGateway(new Gateways()->client($transport), new Gateways()->budget()), $store, new WriteGate(replySilos('live')), approval: new ReplyApproval(lockWait: 0));

    expect($impatient->post(REPLY_REVIEW, 'Thank you')->status)->toBe(ReplyStatus::Busy);
    $lock->release();
    expect($limited->post(REPLY_REVIEW, 'Not approved')->status)->toBe(ReplyStatus::Blocked)
        ->and(new ReplyRequests()->isCurrent(REPLY_REVIEW, (int) $job->request))->toBeTrue();
});

it('keeps a send whose turn a later change took without reaching Google', function (): void {
    [$replies, , $store] = replies(static function (string $method, string $url): ?HttpResponse {
        if ($method === 'PUT') {
            return FakeTransport::json(['comment' => 'Thank you', 'updateTime' => '2026-01-06T10:00:00Z']);
        }

        if ($method !== 'GET' || ! str_contains($url, '/reviews')) {
            return null;
        }

        new ReplyRequests()->begin(REPLY_REVIEW);

        return repliedList('APPROVED');
    });

    expect($replies->post(REPLY_REVIEW, 'Thank you')->stored)->toBeTrue()
        ->and($store->find('locations/2', 'r1')?->replyComment)->toBe('Thank you');
});

it('records what became of a change Google did not make', function (int $status, bool $stored, string $expected): void {
    migrateReviews();
    [$replies] = replies(refusingReply($status, 'No'), $stored);

    $replies->post(REPLY_REVIEW, 'Thank you', by: 'ann');
    $replies->post(REPLY_REVIEW, '', by: 'ann');

    expect(outcomes())->toBe([$expected]);
})->with([
    'refused' => [400, true, 'failed (-) ann'],
    'unreachable' => [500, true, 'failed (-) ann'],
]);

it('records a change the silo does not let through as canceled', function (): void {
    migrateReviews();
    [$replies] = replies(silos: replySilos('off'));

    $replies->post(REPLY_REVIEW, 'Thank you', by: 'ann');
    $replies->delete(REPLY_REVIEW, by: 'ann');

    expect(outcomes())->toBe(['canceled (-) ann', 'canceled (-) ann']);
});

it('records a retry given up, or asked by someone no longer allowed, as canceled', function (): void {
    migrateReviews();
    Queue::fake();
    RetryReviewReply::again(ReplyAction::Post, REPLY_REVIEW, 'Thank you', RetryReviewReply::MAX_ATTEMPTS + 1, 60, 'ann', 1, 3);
    [$replies, $transport, $store] = replies();
    app()->instance(ReviewStore::class, $store);
    app()->instance(EntryScope::class, new InMemoryEntryScope([]));
    retryReply(new RetryReviewReply(ReplyAction::Delete, REPLY_REVIEW, '', 2, 'gone', 1), $replies);

    expect($transport->writes())->toBe([])
        ->and(outcomes())->toBe(['canceled (3) ann', 'canceled (-) gone'])
        ->and(new ReplyHistory()->of('locations/2', 'r1')[0]['comment'])->toBe('Thank you')
        ->and(new ReplyHistory()->of('locations/2', 'r1')[1]['comment'])->toBeNull();
});

/** The number held under one of a review's ordering keys. */
function orderingNumber(string $key): mixed
{
    // The request number is kept by location and review id, the note of what Google took by the whole name
    return Cache::get('listings-management:reply-'.$key.':'.sha1($key === 'request' ? 'locations/2/reviews/r1' : REPLY_REVIEW));
}

it('notes each post and deletion Google takes', function (): void {
    [$replies] = replies(static fn (string $method, string $url): ?HttpResponse => match (true) {
        $method === 'DELETE' => new HttpResponse(200, ''),
        $method === 'PUT' => FakeTransport::json(['comment' => 'Thank you', 'updateTime' => '2026-01-06T10:00:00Z']),
        $method === 'GET' && str_contains($url, '/reviews') => repliedList('APPROVED'),
        default => null,
    });

    $replies->post(REPLY_REVIEW, 'Thank you');
    $posted = orderingNumber('request');

    expect(orderingNumber('written'))->toBe($posted);

    $replies->delete(REPLY_REVIEW);

    expect(orderingNumber('written'))->toBe(orderingNumber('request'))
        ->and(orderingNumber('written'))->not->toBe($posted);
});

it('keeps the number of a retry that is turned away again, so its next try is still current', function (ReplyAction $action): void {
    Queue::fake();
    [$replies, , $store] = replies(refusingReply(429, 'Slow down'));
    app()->instance(ReviewStore::class, $store);
    $action === ReplyAction::Post ? $replies->post(REPLY_REVIEW, 'Thank you') : $replies->delete(REPLY_REVIEW);
    $job = queuedRetry();

    retryReply($job, $replies);

    expect(Queue::pushed(RetryReviewReply::class))->toHaveCount(2)
        ->and(orderingNumber('request'))->toBe($job->request);
})->with([ReplyAction::Post, ReplyAction::Delete]);

it('ties no version to words that are not the saved reply', function (bool $approved): void {
    migrateReviews();
    config()->set('aether-listings-management.reviews.approval', true);
    [$replies, $transport, $store] = replies();

    if ($approved) {
        approvedReply($store);
    }

    expect($replies->post(REPLY_REVIEW, 'Other words')->status)->toBe(ReplyStatus::Blocked)
        ->and($transport->writes())->toBe([])
        ->and(array_slice(outcomes(), -1))->toBe(['canceled (-) -']);
})->with([true, false]);
