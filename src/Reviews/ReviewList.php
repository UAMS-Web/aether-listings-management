<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Reviews;

use DateTimeZone;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewQuery;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ListingAccounts;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyApproval;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyState;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewAssignmentRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewVersionRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Timestamps;

/**
 * The stored reviews a user may see, narrowed, newest first, as the Control Panel page shows them.
 *
 * Everything here, the rows, the total and the filter choices, starts from `ReviewQuery::visibleTo()`.
 */
final class ReviewList
{
    public const int PER_PAGE = 25;

    /**
     * @var array<string, string>
     */
    private array $titles = [];

    public function __construct(
        private readonly ReviewQuery $query,
        private readonly ReviewStore $store,
        private readonly ListingAccounts $accounts,
    ) {}

    /**
     * One page of reviews.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function page(User $user, ReviewFilters $filters, int $page): array
    {
        $at = fn (int $number): LengthAwarePaginator => $this->queued($this->narrow($this->query->visibleTo($user), $filters), $user, $filters)
            ->orderByDesc('review_created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $number);

        $found = $at(max($page, 1));

        // An action can empty the last page, so a page past the end is the last one
        // Asking the last page for itself again reads the same rows
        // @pest-mutate-ignore: GreaterToGreaterOrEqual
        if ($found->currentPage() > $found->lastPage()) {
            $found = $at($found->lastPage());
        }

        return [
            'rows' => $this->rows($found),
            'total' => $found->total(),
            'page' => $found->currentPage(),
            'pages' => $found->lastPage(),
        ];
    }

    /**
     * The locations and providers that have a review the user may see, to filter by.
     *
     * @return array{locations: list<array{value: string, label: string}>, providers: list<array{value: string, label: string}>}
     */
    public function options(User $user): array
    {
        $options = [];

        foreach (['locations' => 'location_entry_id', 'providers' => 'provider_entry_id'] as $name => $column) {
            $choices = [];

            foreach ($this->query->visibleTo($user)->whereNotNull($column)->distinct()->pluck($column) as $id) {
                $choices[] = ['value' => Values::str($id), 'label' => $this->title(Values::str($id))];
            }

            usort($choices, static fn (array $first, array $second): int => [$first['label'], $first['value']] <=> [$second['label'], $second['value']]);
            $options[$name] = $choices;
        }

        return $options;
    }

    /**
     * @param  Builder<ReviewVersionRecord>  $reviews
     * @return Builder<ReviewVersionRecord>
     */
    private function narrow(Builder $reviews, ReviewFilters $filters): Builder
    {
        $reviews
            ->when($filters->location !== null, static fn (Builder $query) => $query->where('location_entry_id', $filters->location))
            ->when($filters->provider !== null, static fn (Builder $query) => $query->where('provider_entry_id', $filters->provider))
            ->when($filters->rating !== null, static fn (Builder $query) => $query->where('rating', $filters->rating))
            ->when($filters->from !== null, static fn (Builder $query) => $query->where('review_created_at', '>=', self::startOf($filters->from, '+0 days')))
            ->when($filters->to !== null, static fn (Builder $query) => $query->where('review_created_at', '<', self::startOf($filters->to, '+1 day')));

        match ($filters->reply) {
            'none' => $reviews->whereNull('reply_comment'),
            'replied' => $reviews->whereNotNull('reply_comment'),
            'pending' => $reviews->where('reply_state', 'PENDING'),
            'rejected' => $reviews->where('reply_state', 'REJECTED'),
            default => null,
        };

        if ($filters->acknowledged !== null) {
            $acknowledged = static fn (QueryBuilder $state) => self::state($state)->whereNotNull('listings_review_states.acknowledged_at');

            $filters->acknowledged === 'yes' ? $reviews->whereExists($acknowledged) : $reviews->whereNotExists($acknowledged);
        }

        if ($filters->needsReply !== null) {
            $wanted = $filters->needsReply === 'yes';

            // What a person set wins; with nothing set, a review with no reply needs one
            $reviews->where(static function (Builder $either) use ($wanted): void {
                $either->whereExists(static fn (QueryBuilder $state) => self::state($state)->where('listings_review_states.needs_reply', $wanted))
                    ->orWhere(static function (Builder $unset) use ($wanted): void {
                        $wanted ? $unset->whereNull('reply_comment') : $unset->whereNotNull('reply_comment');
                        $unset->whereNotExists(static fn (QueryBuilder $state) => self::state($state)->whereNotNull('listings_review_states.needs_reply'));
                    });
            });
        }

        return $reviews;
    }

    /**
     * The queue asked for. A queue only ever narrows what the user may see.
     *
     * @param  Builder<ReviewVersionRecord>  $reviews
     * @return Builder<ReviewVersionRecord>
     */
    private function queued(Builder $reviews, User $user, ReviewFilters $filters): Builder
    {
        // A site that has not migrated for assignments lists every review
        if ($filters->queue === null || ! ReviewAssignmentRecord::kept()) {
            return $reviews;
        }

        $me = Values::str($user->getAuthIdentifier());
        $gated = new ReplyApproval()->required();
        $approves = $gated && ($user->isSuper() || $user->hasPermission('approve review replies') === true);

        if ($filters->queue === 'unassigned') {
            return $reviews->whereNotExists(static fn (QueryBuilder $assignment) => self::assignment($assignment)->whereNotNull('listings_review_assignments.assignee'));
        }

        if ($filters->queue === 'mine') {
            return $reviews->where(static function (Builder $either) use ($me, $approves): void {
                $either->whereExists(static fn (QueryBuilder $assignment) => self::assignment($assignment)->where('listings_review_assignments.assignee', $me));

                if (! $approves) {
                    return;
                }

                // An approval asked of the user is theirs only while the reply waits for one
                $either->orWhere(static function (Builder $approval) use ($me): void {
                    $approval->whereExists(static fn (QueryBuilder $assignment) => self::assignment($assignment)->where('listings_review_assignments.approver', $me))
                        ->whereExists(static fn (QueryBuilder $draft): QueryBuilder => self::submitted($draft));
                });
            });
        }

        // With approval off there is no approval queue, so it narrows nothing
        if (! $gated) {
            return $reviews;
        }

        if (! $approves) {
            return $reviews->whereRaw('1 = 0');
        }

        $before = $filters->waiting === null ? null : Timestamps::column(now()->toDateTimeImmutable()->modify('-'.$filters->waiting.' days'));

        $reviews->whereExists(static fn (QueryBuilder $draft) => self::submitted($draft)
            // Nobody approves what they wrote, so it is not in their queue
            ->whereNot(static fn (QueryBuilder $wrote) => $wrote->whereJsonContains('listings_reply_drafts.authors', $me))
            ->when($before !== null, static fn (QueryBuilder $waited) => $waited->where('listings_reply_drafts.submitted_at', '<=', $before)));

        if ($filters->approver === 'unassigned') {
            $reviews->whereNotExists(static fn (QueryBuilder $assignment) => self::assignment($assignment)->whereNotNull('listings_review_assignments.approver'));
        } elseif ($filters->approver !== null) {
            $approver = $filters->approver === 'me' ? $me : $filters->approver;
            $reviews->whereExists(static fn (QueryBuilder $assignment) => self::assignment($assignment)->where('listings_review_assignments.approver', $approver));
        }

        return $reviews;
    }

    private static function assignment(QueryBuilder $assignment): QueryBuilder
    {
        return $assignment->selectRaw('1')
            ->from('listings_review_assignments')
            ->whereColumn('listings_review_assignments.location', 'listings_review_versions.location')
            ->whereColumn('listings_review_assignments.review_id', 'listings_review_versions.review_id');
    }

    private static function submitted(QueryBuilder $draft): QueryBuilder
    {
        return $draft->selectRaw('1')
            ->from('listings_reply_drafts')
            ->whereColumn('listings_reply_drafts.location', 'listings_review_versions.location')
            ->whereColumn('listings_reply_drafts.review_id', 'listings_review_versions.review_id')
            ->where('listings_reply_drafts.state', ReplyState::Submitted->value);
    }

    private static function state(QueryBuilder $state): QueryBuilder
    {
        return $state->selectRaw('1')
            ->from('listings_review_states')
            ->whereColumn('listings_review_states.location', 'listings_review_versions.location')
            ->whereColumn('listings_review_states.review_id', 'listings_review_versions.review_id');
    }

    private static function startOf(?string $day, string $offset): string
    {
        return Timestamps::text(Timestamps::parse($day)->setTimezone(new DateTimeZone('UTC'))->modify($offset));
    }

    /**
     * @param  LengthAwarePaginator<int, ReviewVersionRecord>  $found
     * @return list<array<string, mixed>>
     */
    private function rows(LengthAwarePaginator $found): array
    {
        $rows = [];

        foreach ($found->items() as $record) {
            $location = Values::str($record->getAttribute('location'));
            $id = Values::str($record->getAttribute('review_id'));
            $review = $this->store->find($location, $id);

            // Purged or deleted since the page was read
            if (! $review instanceof StoredReview) {
                continue;
            }

            $state = $this->store->state($location, $id);

            $rows[] = [
                'location' => $location,
                'reviewId' => $id,
                'rating' => $review->rating,
                'comment' => $review->comment,
                'reviewer' => $review->reviewerAnonymous ? null : $review->reviewerName,
                'createdAt' => $review->createdAt->format('Y-m-d'),
                'locationTitle' => $review->locationEntryId === null ? null : $this->title($review->locationEntryId),
                'providerTitle' => $review->providerEntryId === null ? null : $this->title($review->providerEntryId),
                // The names a reply template is filled with: an entry's title, never its id
                'names' => ['location' => $this->name($review->locationEntryId), 'provider' => $this->name($review->providerEntryId)],
                'reply' => $review->replyComment === null ? null : [
                    'comment' => $review->replyComment,
                    'state' => $review->replyState,
                    'violation' => $review->replyPolicyViolation,
                ],
                'acknowledged' => $state->acknowledgedAt instanceof \DateTimeImmutable,
                'needsReply' => $state->awaitsReply($review),
                'canReply' => $this->accounts->of($location) !== null,
            ];
        }

        return $rows;
    }

    /**
     * An entry's title where it has one.
     */
    private function name(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $title = $this->title($id);

        return $title === $id ? null : $title;
    }

    /**
     * An entry's title, or its id when the entry is gone.
     */
    private function title(string $id): string
    {
        if (! isset($this->titles[$id])) {
            $entry = Entries::find($id);
            $title = $entry instanceof Entry ? Values::str($entry->get('title')) : '';
            $this->titles[$id] = $title === '' ? $id : $title;
        }

        return $this->titles[$id];
    }
}
