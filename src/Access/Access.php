<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Access;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Statamic\Contracts\Auth\User;

/**
 * Which entries limit what a user sees, in reviews and in listing statistics.
 *
 * Permissions say what a user may do; this says which listings it applies to.
 * Super users are never limited, and neither is anyone on a site whose config
 * switches scoping off. Otherwise a host that bound no `EntryScope` shows
 * nothing, so that a missing binding hides reviews instead of showing them.
 */
final class Access
{
    /** What to tell someone who is refused because no scope is bound. */
    public const string UNCONFIGURED = 'Review scoping is not configured on this site, so only super users can see reviews and listing statistics.';

    /**
     * Whether the user is limited by nothing but the host having bound no scope.
     *
     * @param  User  $user  Who is asking.
     */
    public function isUnconfigured(User $user): bool
    {
        return ! $this->bypasses($user) && ! app()->bound(EntryScope::class);
    }

    /**
     * Whether a listing belonging to these entries is in the user's scope: either entry is enough.
     *
     * @param  User  $user  Who is asking.
     * @param  ?string  $locationEntryId  The location entry.
     * @param  ?string  $providerEntryId  The provider entry, for a provider's listing.
     */
    public function covers(User $user, ?string $locationEntryId, ?string $providerEntryId): bool
    {
        if ($this->bypasses($user)) {
            return true;
        }

        if (! app()->bound(EntryScope::class)) {
            return false;
        }

        if ($user->hasPermission('configure collections')) {
            return true;
        }

        $scope = app(EntryScope::class);
        $entries = array_filter([$locationEntryId, $providerEntryId], is_string(...));

        // A listing tied to no entry is for those the host does not limit at all
        if ($entries === []) {
            return $scope->entryIds($user) === null;
        }

        return array_any($entries, static fn (string $entry): bool => $scope->allows($user, $entry));
    }

    /**
     * Limit a query over rows carrying `location_entry_id` and `provider_entry_id`.
     *
     * @template TModel of Model
     *
     * @param  User  $user  Who is asking.
     * @param  Builder<TModel>  $query  The query to limit.
     */
    public function limit(User $user, Builder $query): void
    {
        if ($this->bypasses($user)) {
            return;
        }

        $ids = [];

        if (app()->bound(EntryScope::class)) {
            if ($user->hasPermission('configure collections')) {
                return;
            }

            $ids = app(EntryScope::class)->entryIds($user);

            if ($ids === null) {
                return;
            }
        }

        // An empty list matches no row
        $query->where(static function (Builder $either) use ($ids): void {
            $either->whereIn('location_entry_id', $ids)->orWhereIn('provider_entry_id', $ids);
        });
    }

    /**
     * Whether scoping does not apply to the user, whatever the host bound.
     */
    private function bypasses(User $user): bool
    {
        // Only a plain yes switches scoping off; anything else leaves it on
        return $user->isSuper() || filter_var(config('aether-listings-management.access.unscoped'), FILTER_VALIDATE_BOOL);
    }
}
