<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Reviews;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use UAMSWeb\Aether\People\ListingsManagement\Access\Access;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyHistoryRecord;

/**
 * The reply history of reviews no longer stored, because they expired or Google removed them.
 *
 * Only the history is read: nothing of the review, its reviewer or its earlier versions is kept to show.
 * Who may read a review's history is decided now, by the user's scope against the entries its latest row
 * names, as the review itself would be. A row recorded before rows named their entries names none, which
 * shows it only to those no scope limits. Rows the history's own limit deletes are gone from here too.
 */
final readonly class ClosedReviewHistory
{
    public const int PER_PAGE = 25;

    public function __construct(private Access $access, private ReplyHistory $history) {}

    /**
     * One page of the reviews no longer stored whose history this user may read, the latest step first.
     *
     * @return array{rows: list<array{location: string, reviewId: string, listings: list<string>, steps: list<array{comment: ?string, from: ?string, to: string, by: ?string, at: string, version: ?int}>}>, total: int, page: int, pages: int}
     */
    public function page(User $user, int $page): array
    {
        // A site that has not migrated has no history, or none that says whose it is
        if (! $this->history->kept() || ! $this->history->locates()) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }

        $at = fn (int $number): LengthAwarePaginator => $this->visibleTo($user)
            ->orderByDesc('changed_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $number);

        // The paginator reads a page before the first as the first
        $found = $at($page);

        // A page past the end is the last one
        // Asking the last page for itself again reads the same rows
        // @pest-mutate-ignore: GreaterToGreaterOrEqual
        if ($found->currentPage() > $found->lastPage()) {
            $found = $at($found->lastPage());
        }

        $rows = [];

        foreach ($found->items() as $latest) {
            $location = Values::str($latest->getAttribute('location'));
            $reviewId = Values::str($latest->getAttribute('review_id'));
            $listings = [];

            foreach (['location_entry_id', 'provider_entry_id'] as $column) {
                $id = Values::str($latest->getAttribute($column));

                if ($id !== '') {
                    $listings[] = $this->title($id);
                }
            }

            $rows[] = ['location' => $location, 'reviewId' => $reviewId, 'listings' => $listings, 'steps' => $this->history->of($location, $reviewId)];
        }

        return ['rows' => $rows, 'total' => $found->total(), 'page' => $found->currentPage(), 'pages' => $found->lastPage()];
    }

    /**
     * An entry's title, or its id when the entry is gone or has none.
     */
    private function title(string $id): string
    {
        $entry = Entries::find($id);

        return ($entry instanceof Entry ? Values::str($entry->get('title')) : '') ?: $id;
    }

    /**
     * The latest row of each review no longer stored, for the reviews in the user's scope. No rows without
     * `view reviews`.
     *
     * The limit is the table the query reads from, so nothing added to it can widen it.
     *
     * @return Builder<ReplyHistoryRecord>
     */
    private function visibleTo(User $user): Builder
    {
        $visible = ReplyHistoryRecord::query()
            ->whereIn('id', static function (QueryBuilder $latest): void {
                $latest->selectRaw('max(id)')->from('listings_reply_history')->groupBy('location', 'review_id');
            })
            ->whereNotExists(static function (QueryBuilder $stored): void {
                $stored->selectRaw('1')
                    ->from('listings_review_versions')
                    ->whereColumn('listings_review_versions.location', 'listings_reply_history.location')
                    ->whereColumn('listings_review_versions.review_id', 'listings_reply_history.review_id');
            });

        if (! $user->isSuper() && ! $user->hasPermission('view reviews')) {
            $visible->whereRaw('1 = 0');
        }

        $this->access->limit($user, $visible);

        return ReplyHistoryRecord::query()->fromSub($visible, 'listings_reply_history');
    }
}
