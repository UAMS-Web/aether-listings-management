<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Access;

use Statamic\Contracts\Auth\User;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * A scope held in memory, for tests: a list of entry ids for each user.
 */
final readonly class InMemoryEntryScope implements EntryScope
{
    /**
     * @param  array<string, ?list<string>>  $entries  By user id: the entry ids, or null for no limit. A user not named has none.
     */
    public function __construct(private array $entries = []) {}

    public function entryIds(User $user): ?array
    {
        $id = Values::str($user->getAuthIdentifier());

        return array_key_exists($id, $this->entries) ? $this->entries[$id] : [];
    }

    public function allows(User $user, string $entryId): bool
    {
        $ids = $this->entryIds($user);

        return $ids === null || in_array($entryId, $ids, true);
    }
}
