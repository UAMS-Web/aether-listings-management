<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Access;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Statamic\Contracts\Auth\User;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewVersionRecord;

/**
 * The reviews a user may see: the query every review list, search, count and
 * export starts from.
 */
final readonly class ReviewQuery
{
    public function __construct(private Access $access) {}

    /**
     * One row a review, its latest version, for the reviews in the user's scope.
     * No rows without `view reviews`.
     *
     * The limit is a query scope, which Laravel applies around whatever the caller
     * adds, so a search written with `orWhere` cannot widen it.
     *
     * @param  User  $user  Who is asking.
     * @return Builder<ReviewVersionRecord>
     */
    public function visibleTo(User $user): Builder
    {
        return ReviewVersionRecord::query()->withGlobalScope('visible', function (Builder $query) use ($user): void {
            if (! $user->isSuper() && ! $user->hasPermission('view reviews')) {
                $query->whereRaw('1 = 0');

                return;
            }

            // The entries of the latest version decide, so an earlier one is never a way in
            $query->whereNotExists(static function (QueryBuilder $newer): void {
                $newer->selectRaw('1')
                    ->from('listings_review_versions as newer')
                    ->whereColumn('newer.location', 'listings_review_versions.location')
                    ->whereColumn('newer.review_id', 'listings_review_versions.review_id')
                    ->whereColumn('newer.review_updated_at', '>', 'listings_review_versions.review_updated_at');
            });

            $this->access->limit($user, $query);
        });
    }
}
