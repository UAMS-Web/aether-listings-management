<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\Facades\Permission;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use UAMSWeb\Aether\People\ListingsManagement\Access\Access;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;
use UAMSWeb\Aether\People\ListingsManagement\Access\InMemoryEntryScope;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewPolicy;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewQuery;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * The review permissions, and the limit to a user's entries.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/AccessTest.php
 */
const EVERY_REVIEW_PERMISSION = ['view reviews', 'create review replies', 'approve review replies', 'send review replies', 'acknowledge reviews', 'flag reviews as needing a reply', 'manage review reply templates', 'assign reviews'];

/**
 * A user who is no super user, holding only these permissions, from roles held in memory.
 *
 * @param  string  $id  The user's id.
 * @param  list<string>  $permissions  What the user's role grants.
 */
function member(string $id, array $permissions): FileUser
{
    /** @var ArrayObject<string, FileRole> $roles */
    static $roles = new ArrayObject;

    // Built directly: once the facade is mocked it can no longer make one
    $role = new FileRole;
    $user = User::make();

    if (! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its users in files.');
    }

    $role->handle($id);
    $role->permissions($permissions);
    $roles[$id] = $role;
    Role::shouldReceive('find')->andReturnUsing(static fn (string $handle): ?FileRole => $roles[$handle] ?? null);

    $user->id($id);
    $user->email($id.'@example.com');
    $user->assignRole($id);

    return $user;
}

/** A super user held in memory. */
function superUser(): FileUser
{
    $user = member('the-super-user', []);
    $user->makeSuper();

    return $user;
}

/** A review of one listing, tied to these entries. */
function aReview(string $id, ?string $location, ?string $provider = null, string $updated = '2026-01-02'): StoredReview
{
    return new StoredReview('locations/1', $id, 5, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable($updated), locationEntryId: $location, providerEntryId: $provider);
}

/**
 * Bind a scope giving each user these entry ids.
 *
 * @param  array<string, ?list<string>>  $entries  By user id.
 */
function scopedTo(array $entries): void
{
    app()->instance(EntryScope::class, new InMemoryEntryScope($entries));
}

/**
 * The review ids the user's query lists, in order.
 *
 * @return list<mixed>
 */
function seenBy(FileUser $user): array
{
    return array_values(app(ReviewQuery::class)->visibleTo($user)->orderBy('review_id')->pluck('review_id')->all());
}

beforeEach(function (): void {
    Artisan::call('migrate');

    $store = app(ReviewStore::class);
    $now = new DateTimeImmutable('2026-02-01');

    foreach ([
        aReview('at-a', 'location-a'),
        aReview('at-b', 'location-b'),
        aReview('person-at-b', 'location-b', 'person-a'),
        aReview('nowhere', null),
        // Moved from the first location to the second by a later version
        aReview('moved', 'location-a', null, '2026-01-02'),
        aReview('moved', 'location-b', null, '2026-01-03'),
    ] as $review) {
        $store->save($review, $now);
    }
});

it('registers seven review actions under view reviews, and statistics beside them, in one group', function (): void {
    Permission::boot();
    $groups = [];
    $nested = [];

    foreach (['view reviews', 'view performance metrics', 'export performance metrics'] as $name) {
        $permission = Permission::all()->get($name);

        if (! $permission instanceof Statamic\Auth\Permission) {
            throw new RuntimeException('No permission named '.$name.'.');
        }

        $groups[] = $permission->group();

        $children = $permission->children();

        foreach (is_iterable($children) ? $children : [] as $child) {
            if ($child instanceof Statamic\Auth\Permission) {
                $nested[$name][] = $child->value();
            }
        }
    }

    expect($groups)->toBe(array_fill(0, 3, 'listings_management'))
        ->and($nested)->toBe(['view reviews' => array_slice(EVERY_REVIEW_PERMISSION, 1)]);
});

it('grants nothing to a role that was given nothing', function (): void {
    scopedTo(['u' => null]);
    $user = member('u', ['access cp']);

    foreach ([...EVERY_REVIEW_PERMISSION, 'view performance metrics', 'export performance metrics'] as $permission) {
        expect(Gate::forUser($user)->allows($permission))->toBeFalse();
    }
});

it('lists only the reviews of the entries in scope, either entry being enough', function (): void {
    scopedTo(['a' => ['location-a', 'person-a']]);
    $user = member('a', ['view reviews']);

    // `moved` left the scope with its latest version
    expect(seenBy($user))->toBe(['at-a', 'person-at-b'])
        ->and(app(ReviewQuery::class)->visibleTo($user)->count())->toBe(2)
        ->and(app(ReviewQuery::class)->visibleTo($user)->where('review_id', 'at-b')->exists())->toBeFalse();
});

it('keeps the limit around a search that is written with or', function (): void {
    scopedTo(['a' => ['location-a']]);
    $query = app(ReviewQuery::class)->visibleTo(member('a', ['view reviews']))->where('review_id', 'nothing')->orWhere('review_id', 'at-b')->orWhere('rating', 5);

    expect($query->count())->toBe(1)
        ->and($query->pluck('review_id')->all())->toBe(['at-a']);
});

it('lists the union of the entries of a user in two groups', function (): void {
    scopedTo(['two' => ['location-a', 'location-b']]);

    expect(seenBy(member('two', ['view reviews'])))->toBe(['at-a', 'at-b', 'moved', 'person-at-b']);
});

it('lists a moved review once, as its latest version', function (): void {
    scopedTo(['b' => ['location-b']]);
    $rows = app(ReviewQuery::class)->visibleTo(member('b', ['view reviews']))->where('review_id', 'moved')->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()?->getAttribute('location_entry_id'))->toBe('location-b');
});

it('limits neither a super user, nor a holder of configure collections, nor a user the host does not limit', function (): void {
    $everything = ['at-a', 'at-b', 'moved', 'nowhere', 'person-at-b'];
    scopedTo(['open' => null]);

    foreach ([superUser(), member('curator', ['view reviews', 'configure collections']), member('open', ['view reviews'])] as $user) {
        expect(seenBy($user))->toBe($everything)
            ->and(Gate::forUser($user)->allows('view', aReview('nowhere', null)))->toBeTrue()
            ->and(Gate::forUser($user)->allows('view', aReview('at-b', 'location-b')))->toBeTrue();
    }
});

it('shows nobody but a super user anything while no scope is bound, and says why', function (): void {
    $user = member('a', EVERY_REVIEW_PERMISSION);
    $curator = member('curator', ['view reviews', 'configure collections']);
    $admin = superUser();

    expect(seenBy($user))->toBe([])
        ->and(seenBy($curator))->toBe([])
        ->and(Gate::forUser($user)->inspect('viewAny', StoredReview::class)->message())->toBe(Access::UNCONFIGURED)
        ->and(Gate::forUser($curator)->inspect('view', aReview('at-a', 'location-a'))->message())->toBe(Access::UNCONFIGURED)
        ->and(app(Access::class)->covers($user, 'location-a', null))->toBeFalse()
        ->and(app(Access::class)->isUnconfigured($user))->toBeTrue()
        ->and(app(Access::class)->isUnconfigured($admin))->toBeFalse()
        ->and(seenBy($admin))->toHaveCount(5)
        ->and(Gate::forUser($admin)->allows('view', aReview('at-a', 'location-a')))->toBeTrue();
});

it('leaves the permission alone to govern only where scoping is plainly switched off', function (mixed $setting, bool $off): void {
    config()->set('aether-listings-management.access.unscoped', $setting);
    $user = member('a', ['view reviews']);

    expect(seenBy($user) !== [])->toBe($off)
        ->and(Gate::forUser($user)->allows('view', aReview('nowhere', null)))->toBe($off)
        ->and(seenBy(member('none', ['access cp'])))->toBe([]);
})->with([
    'true' => [true, true],
    'the word true' => ['true', true],
    'false' => [false, false],
    'empty' => ['', false],
    'unset' => [null, false],
    'a word that is no yes' => ['scoped', false],
]);

it('refuses everything without view reviews, whatever else is held', function (): void {
    scopedTo(['u' => null]);
    $user = member('u', array_slice(EVERY_REVIEW_PERMISSION, 1));
    $gate = Gate::forUser($user);

    expect(seenBy($user))->toBe([])
        ->and($gate->allows('viewAny', StoredReview::class))->toBeFalse()
        ->and($gate->allows('manageTemplates', StoredReview::class))->toBeFalse();

    foreach (['view', 'draftReply', 'approveReply', 'sendReply', 'replyDirectly', 'acknowledge', 'flag'] as $action) {
        expect($gate->allows($action, aReview('at-a', 'location-a')))->toBeFalse();
    }
});

it('lets each action through only with its permissions and in scope', function (string $action, string ...$needed): void {
    $scopes = ['full' => ['location-a']];

    foreach (array_keys($needed) as $missing) {
        $scopes['short-'.$missing] = ['location-a'];
    }

    scopedTo($scopes);
    $full = Gate::forUser(member('full', array_values($needed)));

    expect($full->allows($action, aReview('at-a', 'location-a')))->toBeTrue()
        ->and(fn () => $full->authorize($action, aReview('at-b', 'location-b')))->toThrow(AuthorizationException::class);

    // Every permission but one of those it takes
    foreach ($needed as $missing => $permission) {
        $held = array_values(array_filter(EVERY_REVIEW_PERMISSION, static fn (string $held): bool => $held !== $permission));
        $short = Gate::forUser(member('short-'.$missing, $held));

        expect(fn () => $short->authorize($action, aReview('at-a', 'location-a')))->toThrow(AuthorizationException::class);
    }
})->with([
    'view' => ['view', 'view reviews'],
    'draft' => ['draftReply', 'view reviews', 'create review replies'],
    'approve' => ['approveReply', 'view reviews', 'approve review replies'],
    'send' => ['sendReply', 'view reviews', 'send review replies'],
    'reply directly' => ['replyDirectly', 'view reviews', 'create review replies', 'send review replies'],
    'acknowledge' => ['acknowledge', 'view reviews', 'acknowledge reviews'],
    'flag' => ['flag', 'view reviews', 'flag reviews as needing a reply'],
    'assign' => ['assign', 'view reviews', 'assign reviews'],
]);

it('takes view reviews and its own permission to manage templates', function (): void {
    scopedTo([]);

    expect(Gate::forUser(member('t', ['view reviews', 'manage review reply templates']))->allows('manageTemplates', StoredReview::class))->toBeTrue()
        ->and(Gate::forUser(member('v', ['view reviews']))->allows('manageTemplates', StoredReview::class))->toBeFalse();
});

it('gives statistics without review text, within the same scope', function (): void {
    scopedTo(['analyst' => ['location-a']]);
    $analyst = member('analyst', ['view performance metrics', 'export performance metrics']);

    expect(Gate::forUser($analyst)->allows('view performance metrics'))->toBeTrue()
        ->and(Gate::forUser($analyst)->allows('export performance metrics'))->toBeTrue()
        ->and(Gate::forUser($analyst)->allows('viewAny', StoredReview::class))->toBeFalse()
        ->and(seenBy($analyst))->toBe([])
        ->and(app(Access::class)->covers($analyst, 'location-a', null))->toBeTrue()
        ->and(app(Access::class)->covers($analyst, 'location-b', 'person-a'))->toBeFalse()
        ->and(app(Access::class)->covers($analyst, null, null))->toBeFalse();
});

it('refuses a caller that is no user', function (): void {
    expect(app(ReviewPolicy::class)->viewAny(null)->allowed())->toBeFalse();
});

it('answers for one entry as for the list of them', function (): void {
    $scope = new InMemoryEntryScope(['some' => ['x'], 'all' => null]);
    $some = member('some', []);

    expect([$scope->allows($some, 'x'), $scope->allows($some, 'y'), $scope->allows(member('all', []), 'y'), $scope->allows(member('stranger', []), 'x')])->toBe([true, false, true, false])
        ->and($scope->entryIds(member('stranger', [])))->toBe([]);
});

it('allows a review through its provider entry alone', function (): void {
    scopedTo(['p' => ['person-a']]);
    $user = member('p', ['view reviews']);

    expect(Gate::forUser($user)->allows('view', aReview('person-at-b', 'location-b', 'person-a')))->toBeTrue()
        ->and(app(Access::class)->covers($user, 'location-b', 'person-a'))->toBeTrue()
        ->and(seenBy($user))->toBe(['person-at-b']);
});

it('judges an earlier version by where the review is now', function (): void {
    scopedTo(['a' => ['location-a'], 'b' => ['location-b']]);
    $earlier = aReview('moved', 'location-a', null, '2026-01-02');

    expect(Gate::forUser(member('a', ['view reviews']))->allows('view', $earlier))->toBeFalse()
        ->and(Gate::forUser(member('b', ['view reviews']))->allows('view', $earlier))->toBeTrue();
});

it('refuses a review that is no longer stored', function (): void {
    scopedTo(['a' => ['location-a']]);
    $review = aReview('at-a', 'location-a');
    app(ReviewStore::class)->delete('locations/1', 'at-a');

    expect(Gate::forUser(member('a', ['view reviews']))->allows('view', $review))->toBeFalse()
        ->and(Gate::forUser(superUser())->allows('view', $review))->toBeFalse();
});

it('refuses a permission name asked about a review, which would skip the scope', function (string $permission): void {
    scopedTo(['a' => ['location-a']]);
    $gate = Gate::forUser(member('a', EVERY_REVIEW_PERMISSION));

    expect($gate->allows($permission, aReview('at-a', 'location-a')))->toBeFalse()
        ->and($gate->allows($permission, aReview('at-b', 'location-b')))->toBeFalse()
        ->and($gate->allows($permission))->toBeTrue();
})->with(EVERY_REVIEW_PERMISSION);

it('keeps the limit around raw SQL that is written with or', function (): void {
    scopedTo(['a' => ['location-a']]);
    $query = app(ReviewQuery::class)->visibleTo(member('a', ['view reviews']))->whereRaw('review_id = ? or review_id = ?', ['at-b', 'moved']);

    expect($query->count())->toBe(0)
        ->and($query->pluck('review_id')->all())->toBe([]);
});

it(
    'picks out, of several users, those with an ability on a review',
    /**
     * @param  'draftReply'|'replyDirectly'|'approveReply'  $ability
     * @param  list<string>  $expected
     */
    function (string $ability, array $expected): void {
        if (! in_array($ability, ['draftReply', 'replyDirectly', 'approveReply'], true)) {
            throw new RuntimeException('No user is picked out for '.$ability.'.');
        }

        $review = aReview('at-a', 'location-a');
        scopedTo(['writer' => ['location-a'], 'sender' => ['location-a'], 'approver' => ['location-a'], 'elsewhere' => ['location-b']]);
        $users = [
            member('elsewhere', ['view reviews', 'create review replies', 'approve review replies', 'send review replies']),
            member('writer', ['view reviews', 'create review replies']),
            member('sender', ['view reviews', 'create review replies', 'send review replies']),
            member('approver', ['view reviews', 'approve review replies']),
        ];

        expect(array_map(static fn (Statamic\Contracts\Auth\User $user): mixed => $user->getAuthIdentifier(), app(ReviewPolicy::class)->among($ability, $users, $review)))->toBe($expected);
    }
)->with([
    'draft' => ['draftReply', ['writer', 'sender']],
    'reply directly' => ['replyDirectly', ['sender']],
    'approve' => ['approveReply', ['approver']],
]);

it('picks out nobody for a review that is not stored', function (): void {
    $review = aReview('at-a', 'location-a');
    scopedTo(['writer' => ['location-a']]);
    app(ReviewStore::class)->delete($review->location, $review->reviewId);

    expect(app(ReviewPolicy::class)->among('draftReply', [member('writer', ['view reviews', 'create review replies'])], $review))->toBe([]);
});
