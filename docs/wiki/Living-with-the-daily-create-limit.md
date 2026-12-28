Google counts listing creates per day in Pacific time and refuses the rest of the day with an HTTP 429 once its limit is used. On 2026-10-30 it accepted 102 creates of 117 and refused the others. The add-on stops short of that limit and defers the creates it holds back, from v0.4.0 on. Updates are never counted or paused.

## How it works

- **A budget.** At most `create_budget` creates are sent in one Pacific day (default 90). The day is read in `America/Los_Angeles`, never at a fixed offset, so the reset stays at midnight across the daylight saving change. A budget of zero sends no creates.
- **A pause.** A per-day refusal from Google pauses every create until the next Pacific midnight. A per-minute refusal does not pause: it is an `error` outcome marked `retryable`.
- **Every create sent counts**, whatever Google answers, since Google counts the request.
- **A deferred create** has the action `deferred` and a reason that names why and when: `Creates paused by Google's daily create limit; creates resume at <time>` or `Daily create budget of <n> spent; creates resume at <time>`. The outcome's `resume_at` carries the same time as a Unix time, and `toArray()` gives it in Pacific time. The queue makes the job available again at that time. For a manual run, use the time printed by the command to decide when to run it again.
- **A dry run** never reaches the quota. It reports `create` as it would, whatever the budget.

## Keep the count between runs

**The count does not have to survive a cache clear.** It paces creates under Google's own daily limit, and a clear can only let one day send up to the budget twice; Google's refusal then sets the pause again. What a clear must not lose is the name of a listing already created, which is what stops a second one being created, and the add-on keeps that in its state directory instead (see [Host setup checklist](Host-setup-checklist.md)).

`Listings\ListingSyncRunner` uses the shared cache through `Laravel\CacheCreateQuotaStore` by default. This preserves the count and pause across runs. Code that builds `Sync` directly can pass the same store through `CreateQuota` to preserve its count:

```php
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuota;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;

$quota = new CreateQuota(app(CreateQuotaStore::class), $config['create_budget']);
$sync = new Sync($client, $silos, $index, $logger, quota: $quota);
```

A custom `CreateQuotaStore` implements `pausedUntil()`, `pauseUntil()`, `created()` and `recordCreate()`. Runs can overlap, so `recordCreate()` should add one atomically.

## Draining a backlog

A backlog drains at up to `create_budget` creates per Pacific day. A backlog of 400 at the default takes five days. When a queue worker is running, it picks up the deferred jobs as they become available after the reset.

## Reference

- [Configuration](Configuration.md): `create_budget`.
- [Outcomes and actions](Outcomes-and-actions.md): the `deferred` action.
