<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Access;

use Statamic\Contracts\Auth\User;

/**
 * Which entries a user may act on: the host's organization model, as this add-on
 * asks for it.
 *
 * Version 1. The host binds an implementation in the container:
 *
 *     $this->app->bind(EntryScope::class, OrganizationEntryScope::class);
 *
 * The ids are those of `people` and `clinical_locations` entries, as stored on a
 * review. A change to a method here that a host's implementation would not
 * satisfy raises the version and is a breaking release.
 *
 * Both methods must agree: `allows()` is true exactly for the ids `entryIds()`
 * lists, and for every id when `entryIds()` is null. The add-on never asks about
 * a super user, a holder of `configure collections`, or anyone where scoping is
 * switched off.
 */
interface EntryScope
{
    /**
     * Every entry the user may act on.
     *
     * @param  User  $user  Who is asking.
     * @return ?list<string> The entry ids, or null when the user is not limited.
     */
    public function entryIds(User $user): ?array;

    /**
     * Whether the user may act on one entry.
     *
     * @param  User  $user  Who is asking.
     * @param  string  $entryId  The entry.
     */
    public function allows(User $user, string $entryId): bool;
}
