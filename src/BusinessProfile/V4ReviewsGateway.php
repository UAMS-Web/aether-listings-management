<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

use InvalidArgumentException;

/**
 * Reviews through the Google My Business v4 API.
 *
 * Only reads are paced and retried. A refused write is thrown at once, for the
 * caller to decide whether to send it again.
 */
final readonly class V4ReviewsGateway implements ReviewsGateway
{
    /** The Google My Business v4 API. */
    private const string URL = 'https://mybusiness.googleapis.com/v4';

    /** The stars each rating name stands for. */
    private const array STARS = ['ONE' => 1, 'TWO' => 2, 'THREE' => 3, 'FOUR' => 4, 'FIVE' => 5];

    /**
     * @param  Client  $client  Signs and sends each request.
     * @param  ReadBudget  $budget  The pace of this API's reads.
     */
    public function __construct(private Client $client, private ReadBudget $budget = new ReadBudget) {}

    public function page(string $account, string $listing, string $pageToken = '', int $pageSize = self::MAX_PAGE_SIZE, string $orderBy = 'updateTime desc'): ReviewPage
    {
        $query = ['pageSize' => $this->size($pageSize), 'orderBy' => $orderBy] + ($pageToken !== '' ? ['pageToken' => $pageToken] : []);
        $data = $this->budget->read(fn (): array => $this->client->request('GET', self::URL.'/'.$account.'/'.$listing.'/reviews', $query));

        $count = $data['totalReviewCount'] ?? null;
        $average = $data['averageRating'] ?? null;

        return new ReviewPage(
            array_map(fn (array $review): Review => $this->review($review), Values::arrays($data['reviews'] ?? null)),
            Values::str($data['nextPageToken'] ?? null),
            is_int($count) ? $count : null,
            is_int($average) || is_float($average) ? (float) $average : null,
        );
    }

    public function batch(string $account, array $listings, string $pageToken = '', int $pageSize = self::MAX_PAGE_SIZE, string $orderBy = 'updateTime desc'): ReviewPage
    {
        if ($listings === [] || count($listings) > self::MAX_BATCH) {
            throw new InvalidArgumentException('A batch takes 1 to '.self::MAX_BATCH.' listings, not '.count($listings).'.');
        }

        // Built one at a time, so a filtered list is still sent as a JSON array
        $names = [];

        foreach ($listings as $listing) {
            $names[] = $account.'/'.$listing;
        }

        $body = [
            'locationNames' => $names,
            'pageSize' => $this->size($pageSize),
            'orderBy' => $orderBy,
        ] + ($pageToken !== '' ? ['pageToken' => $pageToken] : []);

        // A POST that only reads, so it is paced and retried like the rest
        $data = $this->budget->read(fn (): array => $this->client->request('POST', self::URL.'/'.$account.'/locations:batchGetReviews', [], $body));

        return new ReviewPage(
            array_map(fn (array $entry): Review => $this->review(Values::arr($entry['review'] ?? null), Values::str($entry['name'] ?? null)), Values::arrays($data['locationReviews'] ?? null)),
            Values::str($data['nextPageToken'] ?? null),
        );
    }

    public function get(string $review): Review
    {
        return $this->review($this->budget->read(fn (): array => $this->client->request('GET', self::URL.'/'.$review)));
    }

    public function updateReply(string $review, string $comment): ReviewReply
    {
        return $this->reply($this->client->request('PUT', self::URL.'/'.$review.'/reply', [], ['comment' => $comment]));
    }

    public function deleteReply(string $review): void
    {
        $this->client->request('DELETE', self::URL.'/'.$review.'/reply');
    }

    /**
     * A page size within what Google takes.
     */
    private function size(int $pageSize): int
    {
        return max(1, min(self::MAX_PAGE_SIZE, $pageSize));
    }

    /**
     * A review from Google's resource.
     *
     * @param  array<array-key, mixed>  $data  The `Review` resource.
     * @param  string  $location  The listing's name; read from the review's own name when empty.
     *
     * @throws ApiException When the resource has no name, so a blank review is never returned.
     */
    private function review(array $data, string $location = ''): Review
    {
        $name = Values::str($data['name'] ?? null);

        if ($name === '') {
            throw new ApiException('Google API read failed: a review came without its name');
        }

        $reviewer = Values::arr($data['reviewer'] ?? null);
        $reply = Values::arr($data['reviewReply'] ?? null);

        return new Review(
            $name,
            Values::str($data['reviewId'] ?? null),
            $this->listing($location !== '' ? $location : explode('/reviews/', $name)[0]),
            new Reviewer(
                $this->text($reviewer['displayName'] ?? null),
                $this->text($reviewer['profilePhotoUrl'] ?? null),
                ($reviewer['isAnonymous'] ?? null) === true,
            ),
            self::STARS[Values::str($data['starRating'] ?? null)] ?? null,
            Values::str($data['comment'] ?? null),
            $this->text($data['createTime'] ?? null),
            $this->text($data['updateTime'] ?? null),
            $reply === [] ? null : $this->reply($reply),
        );
    }

    /**
     * A listing's name without its account, `locations/456`, as the other calls take it.
     */
    private function listing(string $name): string
    {
        $at = strpos($name, 'locations/');

        return $at === false ? $name : substr($name, $at);
    }

    /**
     * A reply from Google's resource.
     *
     * @param  array<array-key, mixed>  $data  The `ReviewReply` resource.
     */
    private function reply(array $data): ReviewReply
    {
        return new ReviewReply(
            Values::str($data['comment'] ?? null),
            $this->text($data['updateTime'] ?? null),
            $this->text($data['reviewReplyState'] ?? null),
            $this->text($data['policyViolation'] ?? null),
        );
    }

    /**
     * A value as text, or null when Google left it out.
     */
    private function text(mixed $value): ?string
    {
        $text = Values::str($value);

        return $text === '' ? null : $text;
    }
}
