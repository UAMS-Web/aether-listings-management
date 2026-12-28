The add-on cannot do some of its setup for the host, and a step missed reads as a silent no-op: nothing is synced, nothing is queued, a page is missing. This page lists what a host site does, in the order it does it, where each step is done, what happens without it, and how to confirm it worked. A site's setup ticket can point here instead of rebuilding the list. Each step links to the page that explains it in full.

Steps 1 to 6 are enough for a dry run. Steps 7 to 11 switch on the automatic sync and the dashboard. Steps 12 and 13 apply only to the review and statistics features.

## 1. Install the package

- **Where:** the site's `composer.json`, through `composer require uams-web/aether-listings-management`.
- **Without it:** nothing below exists.
- **Confirm:** `php please listings-management:sync --help` prints the command's options.
- **Explained in:** [Installation (README)](https://github.com/UAMS-Web/aether-listings-management#installation).

## 2. Publish the configuration

- **Where:** `php artisan vendor:publish --tag=aether-listings-management-config` copies the file to `config/aether-listings-management.php`.
- **Without it:** the add-on reads its shipped defaults, and every default leaves the sync doing nothing. Silos and modes cannot be set.
- **Confirm:** `config/aether-listings-management.php` exists in the site. A published file replaces a whole block it names, so the `sync` block, for example, carries `enabled`, `per_minute` and both `queue` keys.
- **Explained in:** [Configuration](Configuration.md).

## 3. Set the credentials

- **Where:** the site's environment: `GOOGLE_BUSINESS_PROFILE_CLIENT_ID`, `GOOGLE_BUSINESS_PROFILE_CLIENT_SECRET` and `GOOGLE_BUSINESS_PROFILE_REFRESH_TOKEN`. The refresh token has to be granted for the Business Profile scope.
- **Without it:** with any one of the three missing, nothing is synced, and the scheduled review sweep, metrics and orphan runs are skipped.
- **Confirm:** the Listings Sync page in the Control Panel says the credentials are set (it never shows them).
- **Explained in:** [Your first dry run](Your-first-dry-run.md#2-set-the-credentials).

## 4. Define each silo

- **Where:** `silos` in the published configuration file. The add-on ships `silos` empty, so every host defines its own: a name, the brand slug (or `null` for the default brand), and the `provider` and `location` account groups (`accounts/...`).
- **Without it:** a location whose brand has no silo is never synced.
- **Confirm:** the Listings Sync page lists the silo with its two account groups.
- **Explained in:** [Configuration](Configuration.md#silos) and [Your first dry run](Your-first-dry-run.md#3-define-a-silo-in-dry-run-mode).

## 5. Set the modes and the production host

- **Where:** `modes` in the configuration file, or the Listings Sync page. A mode saved on that page wins over the one in the file. `BUSINESS_PROFILE_PRODUCTION_HOST` names the host a live silo writes from, and `BUSINESS_PROFILE_PRODUCTION_MARKER` names a file outside the site's folder whose first line is the folder the live site is in. **Create that file before upgrading a live site**, or its live silos run as dry runs until it exists.
- **Without it:** `modes` ships empty, and a silo with no mode is off. With no production host or no marker, nothing is ever written, and a live silo on any other host, or in a copy of the site, runs as a dry run.
- **Confirm:** a dry run reports what it would do: `php please listings-management:sync <entry id> --silo=<name> --dry-run`.
- **Explained in:** [Your first dry run](Your-first-dry-run.md) and [Going live for a brand](Going-live-for-a-brand.md).

## 6. Give a role the sync permission

- **Where:** the Control Panel role editor. The permission is `manage listing sync`.
- **Without it:** no role has it until one is given it, so only super users see the Listings Sync page and the Listings Sync Log under Tools, and the dashboard widget stays hidden for everyone else.
- **Confirm:** sign in as a user of that role and open Tools.
- **Explained in:** [Configuration](Configuration.md#control-panel).

## 7. Run a queue worker

- **Where:** the host's process manager. The connection and queue come from `BUSINESS_PROFILE_SYNC_QUEUE_CONNECTION` and `BUSINESS_PROFILE_SYNC_QUEUE`, which default to the application's. Where reviews are on, a rate-limited reply waits on its own pair, `BUSINESS_PROFILE_REVIEWS_QUEUE_CONNECTION` and `BUSINESS_PROFILE_REVIEWS_QUEUE`, and the review import's job needs the connection's `retry_after` set above 300 seconds.
- **Without it:** queued syncs wait and nothing runs. A connection that runs jobs at once or drops them is refused with a warning.
- **Confirm:** save a published location and check that the Listings Sync Log gains an entry once the worker has run.
- **Explained in:** [Configuration](Configuration.md#syncing-a-saved-entry).

## 8. Run the scheduler

- **Where:** the host's scheduler, which runs `php artisan schedule:run` every minute.
- **Without it:** the hourly purge of stored Google data, the hourly review sweep, the daily metrics run at 06:00 and the daily closing of orphaned listings at 05:00 never run. Each of the last three is also skipped while a credential is missing.
- **Confirm:** `php artisan schedule:list` shows the add-on's commands.
- **Explained in:** [Configuration](Configuration.md#data-retention) and [Outcomes and actions](Outcomes-and-actions.md#orphaned-listings).

## 9. Keep the state directory and share the cache

- **Where:** the saved modes, the activity log and the listing records (the name Google gave each listing, and the photos sent to it) are files in `storage/statamic/listings-management`, or in the directory `state_path` names. They survive `php artisan cache:clear`. The create count, any pause and the settled fingerprints are kept in the default cache; a clear resets them without harm, as a restarted count only paces creates, and a lost fingerprint only makes the next run check each listing with Google again.
- **Without it:** a deploy that replaces the directory loses the saved modes (every silo is off while they cannot be read), the log, and the listing records: a listing created but not yet shown by Google can then be created a second time, and photos already sent are sent again. A cache that a deploy clears, or that workers do not share, loses the day's create count.
- **Confirm:** save a mode, deploy, and read the mode back on the Listings Sync page. The web server, the queue worker and the scheduler all need to read and write the directory. Servers that do not share storage each keep their own, unless the site binds `Listings\ModeStore`, `Listings\ActivityLog` and `Listings\ListingRecords`.
- **Explained in:** [Configuration](Configuration.md#the-dashboard-widget) and [Living with the daily create limit](Living-with-the-daily-create-limit.md).

## 10. Switch on the automatic sync

- **Where:** `BUSINESS_PROFILE_SYNC_ENABLED=true` in the environment, after the dry run reads right and the silo is ready ([Going live for a brand](Going-live-for-a-brand.md)). A site that listens for entry saves itself removes its listener first, or both queue a sync, and keeps its own job class until the jobs already queued have run.
- **Without it:** saving or publishing an entry queues nothing, and the sync pages and widget are not shown.
- **Confirm:** save a published location or provider; the job appears on the queue about 20 seconds later.
- **Explained in:** [Configuration](Configuration.md#syncing-a-saved-entry).

## 11. Place the dashboard widget

- **Where:** `widgets` in the host's `config/statamic/cp.php`: `['type' => 'listing_sync', 'width' => 50]`.
- **Without it:** the add-on registers the widget but nothing shows it.
- **Confirm:** the dashboard shows the widget to a user holding `manage listing sync`, with the sync switched on.
- **Explained in:** [Configuration](Configuration.md#the-dashboard-widget).

## 12. Switch on reviews or statistics, and migrate

- **Where:** `BUSINESS_PROFILE_REVIEWS_ENABLED` and `BUSINESS_PROFILE_PERFORMANCE_ENABLED`, then `php artisan migrate`.
- **Without it:** both default to off, so no tables are loaded, the retention settings and permissions do not exist, and the review and metrics commands have nothing to store.
- **Confirm:** the add-on's settings page in the Control Panel shows the retention settings, and the role editor lists the **Google Business Profile** permissions.
- **Explained in:** [Configuration](Configuration.md#data-retention) and [Configuration](Configuration.md#review-and-statistics-access).

## 13. Bind the entry scope, or choose the unscoped setting

- **Where:** the host binds `Access\EntryScope`, which returns the ids of the `people` and `clinical_locations` entries a user may act on, and grants the review and statistics permissions to roles. Alternatively `BUSINESS_PROFILE_ACCESS_UNSCOPED=true` makes the permission alone govern.
- **Without it:** with no scope bound, only super users see any review or statistic, and everyone else is told scoping is not configured. The unscoped setting shows every listing to everyone holding the permission, review text included, so it is chosen deliberately.
- **Confirm:** sign in as a scoped user and check that only that user's locations and providers are listed.
- **Explained in:** [Configuration](Configuration.md#review-and-statistics-access).
