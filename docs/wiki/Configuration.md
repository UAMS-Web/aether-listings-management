The add-on's settings live in one file, `config/aether-listings-management.php`. Statamic merges it into the application's configuration under the handle `aether-listings-management`, so `config('aether-listings-management.silos')` reads a key. To change a setting, publish the file to the site:

```bash
php artisan vendor:publish --tag=aether-listings-management-config
```

No credential or account group identifier belongs in the file shipped with the add-on: credentials come from the environment, and the account groups are set in the site's own copy. Every default leaves the sync doing nothing.

## Keys

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `credentials.client_id` | text | `GOOGLE_BUSINESS_PROFILE_CLIENT_ID`, else empty | The OAuth client the sync signs in with. |
| `credentials.client_secret` | text | `GOOGLE_BUSINESS_PROFILE_CLIENT_SECRET`, else empty | The OAuth client secret. |
| `credentials.refresh_token` | text | `GOOGLE_BUSINESS_PROFILE_REFRESH_TOKEN`, else empty | A refresh token granted for the Business Profile scope. With any of the three missing, nothing is synced. |
| `production_host` | host name | `BUSINESS_PROFILE_PRODUCTION_HOST`, else empty | The host a live silo writes from. Anywhere else a live silo runs as a dry run. Empty means no host is production, so nothing is ever written. Compared without letter case. |
| `silos` | map of silo name to silo | empty | One brand's pair of Google account groups each. See [Silos](#silos). A location whose brand has no silo is never synced. |
| `modes` | map of silo name to `off`, `dry-run` or `live` | empty | Each silo's mode, unless one is saved on the Control Panel settings page. A silo with no mode, or a value that is not one of the three, is off. |
| `create_budget` | whole number | `90` | The most listings created in one Pacific day. Updates do not count. See [Living with the daily create limit](Living-with-the-daily-create-limit.md). |
| `mapping` | map | see [Mapping](#mapping) | Which entry field each part of a listing is read from. |
| `content.locations`, `content.providers`, `content.organizations` | collection handles | `clinical_locations`, `people`, `organizations` | The collections listings are made from. |
| `content.provider_locations` | field handle | `clinical_locations` | The field on a provider that names its locations. |
| `content.public_site` | site handle | `health` | The site a provider's listing links to. |
| `content.production_root` | URL | `https://uamshealth.com` | That site's address in production. A live provider listing is not written while the site has any other address. |
| `content.service_line_field` | field handle | `service_line` | The field on a location and on a provider that names its service lines, which the statistics page groups by. |
| `sync.enabled` | boolean | `BUSINESS_PROFILE_SYNC_ENABLED`, else `false` | Enables queueing on entry events, the sync pages, and the dashboard widget display. |
| `sync.queue.connection`, `sync.queue.name` | connection and queue names | `BUSINESS_PROFILE_SYNC_QUEUE_CONNECTION` and `BUSINESS_PROFILE_SYNC_QUEUE`, else the application's defaults | The queue the add-on uses for listing sync jobs. |
| `sync.per_minute` | positive whole number | `4` | The maximum number of jobs the queue-all action schedules per minute. |
| `state_path` | directory | `storage/statamic/listings-management` | Persistent storage for saved modes and the activity log. |
| `reviews.enabled` | boolean | `BUSINESS_PROFILE_REVIEWS_ENABLED`, else `false` | Switches on review storage. See [Data retention](#data-retention). |
| `reviews.approval` | boolean | `BUSINESS_PROFILE_REVIEWS_APPROVAL`, else `false` | Makes every reply take the [approval path](#reply-approval). |
| `reviews.queue.connection`, `reviews.queue.name` | connection and queue names | `BUSINESS_PROFILE_REVIEWS_QUEUE_CONNECTION` and `BUSINESS_PROFILE_REVIEWS_QUEUE`, else the application's defaults | Where a rate-limited review reply waits to be sent again. |
| `performance.enabled` | boolean | `BUSINESS_PROFILE_PERFORMANCE_ENABLED`, else `false` | Switches on daily metric storage. See [Data retention](#data-retention). |

| `access.unscoped` | boolean | `BUSINESS_PROFILE_ACCESS_UNSCOPED`, else `false` | Shows every listing to everyone holding the permission. See [Review and statistics access](#review-and-statistics-access). |

## Syncing a saved entry

With `sync.enabled` on (`BUSINESS_PROFILE_SYNC_ENABLED`), saving a published entry of the location or provider collection, or reaching its publication time, queues `Listings\SyncListingEntry` for it, 20 seconds later. Saves and publications inside that wait queue one job. A queue worker has to be running, and `sync.queue.connection` and `sync.queue.name` say where the job goes; a connection that runs jobs at once or drops them is refused with a warning. Nothing is queued while every silo is off. A published configuration file replaces the whole `sync` block, so one that names it carries `enabled`, `per_minute` and both `queue` keys.

A site that listens for these events itself removes its listener when it switches this on, or both queue a sync. It keeps its own job class until the jobs already queued have run, since a worker cannot run a job whose class is gone.

To sync by hand, run `php please listings-management:sync` with the ids of location or provider entries, or with `--all` for every published one. `--silo=<name>` limits the run to one silo, and `--dry-run` runs every silo that is not off as a dry run. It prints one line for each listing and exits non-zero for an error, a review or a stop. It refuses to start while a queued sync holds the lock, and stops at a rate limit or at the daily create pause, saying when creates resume. It neither reads nor writes the fingerprint a queued run skips on, so a listing the queue has settled is checked again. A run that is killed leaves the lock for up to an hour, and queued syncs wait it out. It does not need `sync.enabled`.

## Control Panel

The add-on adds one item to Tools, **Listings Management**, with the screens a user may open as its children. The item opens a landing screen that lists those screens in one panel, each with its icon and a line about it, and it shows only to a user who may open at least one of them. A screen is listed only where its feature is switched on, and only to a user holding the permission it asks for. With `sync.enabled` on, two screens are opened by the `manage listing sync` permission. No role has it until one is given it.

- **Listings Sync** shows each configured silo with its account groups and sets its mode to off, dry run or live. A saved mode wins over `modes` in configuration and takes effect on the next run. Silos are defined in configuration only. The page says whether the credentials are set and never shows them. It also queues a sync of every published location and provider.
- **Listings Sync Log** lists what runs did, newest first, up to 300 entries, filtered by action and silo. A listing that already matched is not listed. A listing left for review or in error is also held under Needs attention, one entry a store code, until a later run for that store code settles. A dry run is logged and settles nothing it would have changed.

### The dashboard widget

The add-on registers a `listing_sync` dashboard widget. To place it on the dashboard, add it to `widgets` in `config/statamic/cp.php`:

```php
'widgets' => [['type' => 'listing_sync', 'width' => 50]],
```

The widget appears when `sync.enabled` is on and the user has the `manage listing sync` permission. It shows:

- **One status:** `Off` (every silo off), `Backed off until <time>` (the worker still has a retry for a queued run Google refused), `Creates paused until <time>` (Google refused a create for the day, or the budget is spent), `Dry run` (no silo is live), `Running` or `Idle`, in that order of precedence.
- **Creates sent by this site** today against `create_budget`, and on each of the last seven Pacific days. Google reports no remaining quota to this integration, so the Google Cloud console is the authority.
- **The queue:** the sync jobs ready now and delayed, and a count for each of the next 24 hours. It is read from a `database` or single-server `redis` queue; on any other driver it says the queue cannot be counted.
- **The last 24 hours:** how many log entries are creates, updates, reviews or errors, so a listing logged more than once counts each time, each linking to the log filtered to that action. A dry run counts what it would have done.

The widget makes no call to Google and does not refresh itself.

The saved modes and the log are two files in `storage/statamic/listings-management`, or in the directory `state_path` names. A deploy has to keep that directory, and servers that do not share storage each keep their own: bind `Listings\ModeStore` and `Listings\ActivityLog` to keep them elsewhere. While the saved modes cannot be read, every silo is off. The web server, the queue worker and the scheduler all need to read and write that directory, as they do the rest of `storage`. A run that cannot reach Google at all leaves each of its listings in error.

`Listings\QueueAllListings::queue()` queues every published location and provider, spaced so that no more than `sync.per_minute` jobs (4 by default) start in a minute. Each of those jobs checks Google even where nothing changed here since the listing was last settled. It returns how many entries the pass covers, 0 with every silo off, or null where the queue connection keeps no jobs. An entry still waiting from an earlier pass is not queued again, and a save is queued as usual while a pass is waiting.

The job calls `Listings\ListingSyncRunner::run($entryId)`, which syncs the listings of one location or provider entry and can be called directly. It returns the time to run again when another run holds the lock or Google has paused creates, and null when there is nothing left to do, and it throws `RateLimitedException` for a failure to retry. The add-on binds what reaches Google and what keeps the create count, so a site binds neither:

- `Transport`: `Laravel\HttpClientTransport`, which sends through Laravel's HTTP client, waits 5 seconds to connect and 20 for a reply, and follows no redirect.
- `CreateQuotaStore`: `Laravel\CacheCreateQuotaStore`, which keeps the day's count and any pause in the default cache. Use a cache that every worker shares and that a deploy does not clear.
- `Credentials`: read from the `credentials` keys. With one missing, nothing is sent to Google.

A binding of the site's own replaces each. Two more bindings are optional:

- `Listings\ProviderEligibility` says which providers get listings. **With none bound, every published provider is eligible.**
- `Listings\SpecialHoursSource` gives a location's holiday hours and temporary changes, merged with any closures that apply to it. It receives the entry and what its mapped special hours field holds. **With none bound, no special hours are written**, and what Google holds is left as it is.

## Review and statistics access

### Reply approval

With `reviews.approval` on, a reply is no longer written and sent in one step. It is saved as a draft, submitted, approved by someone who wrote none of it, then sent. An approver can return it to draft. Each of submit, approve and send takes the reply checklist. Editing the text, or a change to the review itself, means it has to be approved again. Writing and submitting take `create review replies`, approving and returning take `approve review replies`, and sending takes `send review replies`, each only for a review in the user's scope. The switch is one for the whole add-on, and it needs `php artisan migrate` once after upgrading.

### Reply templates

A template is reusable reply text with a name, kept by the add-on and shared by every listing. Anyone writing a reply can insert one into the form and edit it before it goes on. `{location}` and `{provider}` are filled with the titles of the review's location and provider entries; one with no name to fill it stays in the text, and a reply that still holds a word in braces is not sent or submitted for approval. Holders of `manage review reply templates` add, edit and delete templates from **Reply templates** on the reviews page. Saving a template takes the reply checklist, and it needs `php artisan migrate` once after upgrading.

Switching on reviews or performance adds permissions to the role editor, in the group **Google Business Profile**. No role is granted any of them on install, and super users pass every check.

| Permission | Allows |
| --- | --- |
| `view reviews` | See reviews. The ones below it need it. |
| `create review replies` | Write and edit a draft reply. |
| `approve review replies` | Approve a submitted reply. |
| `send review replies` | Send an approved reply to Google. A reply written and sent in one step needs this and `create review replies`. |
| `acknowledge reviews` | Mark a review as looked at. |
| `flag reviews as needing a reply` | Flag a review, or clear the flag. |
| `manage review reply templates` | Edit the reply templates. |
| `assign reviews` | Assign a review, or its reply's approval, to someone. |
| `view performance metrics` | See listing statistics, without seeing reviews. |
| `export performance metrics` | Export listing statistics. |

A permission says what a user may do. Which listings it applies to is the user's scope, which the site supplies by binding `Access\EntryScope`: the ids of the `people` and `clinical_locations` entries a user may act on. A review is in scope when either of its entries is.

- Super users are never limited. With a scope bound, neither are holders of **Configure Collections**.
- **With no scope bound, only super users see anything.** Others are told that scoping is not configured.
- A review tied to no entry is visible only to users who are not limited.
- Setting `access.unscoped` makes the permission alone govern. **This is an exposure to choose deliberately**: review text can describe care, and everyone holding `view reviews` then sees all of it. It is for a site with no organization model.

### Assigning reviews

Reviews sit in a shared queue, and a holder of `assign reviews` can give one to a person, for a review in their own scope. A review can be assigned to anyone who may write its reply, and a submitted reply's approval can be asked of anyone who may approve it and wrote none of it; the page offers only those people and the server refuses anyone else. An assignment grants nothing: a person who loses the scope stops seeing the review, one who loses the permission to reply or approve can no longer do it, and everyone else who is eligible still finds the review. A request to approve ends when the reply is edited, approved or returned to draft, and an assignment is deleted with its review. With approval off, only those who may both write and send a reply can be assigned. The reviews page filters to **Assigned to me**, **Not assigned** and, with approval on, **Waiting for approval**, which narrows by how long a reply has waited and by who was asked. It needs `php artisan migrate` once after upgrading.

### Retries and newer changes

A change Google asks to slow down on waits in the queue and is tried again. Changes to one review's reply are sent one at a time: a later post or deletion replaces an earlier one still waiting, so old wording is never put over a newer reply and a deleted reply is not brought back. A retry also checks the sender's permissions and listings again, and with approval on sends only the version that was approved; editing the reply or returning it to draft needs a new approval.

### Reply history

Each step a reply takes adds a row: saved as a draft, submitted, approved, returned to draft, sent, rejected by Google or deleted, with the text at that moment, the user and the time. Rows are never rewritten, hold nothing the reviewer wrote, and stay when the review is deleted. The reviews page shows them on each review to anyone who may see it, drafts included. They are kept for good unless **Days to keep reply history** is set in the add-on's settings; the hourly purge then deletes older rows, whatever the limit on Google's data is. It needs `php artisan migrate` once after upgrading, and a reply sent before that is not recorded. A change that was asked for and not made has its own row: replaced by a later change, canceled because the sender, the review or the approval no longer allowed it, or not confirmed by Google, which covers both a refusal and no answer. A row about a saved reply names its version. When a review expires here or Google removes it, its unsent reply and its assignments are deleted with it, and the history gains a last step saying which of the two happened, with the unsent text where there was one; a retry still queued for it is not sent, even if the review is stored again by then, and records the same reason when it runs. A retry already waiting when this is installed is not sent either, and records that a later change replaced it. **Reply history of deleted reviews**, linked from the reviews page, lists the steps of reviews no longer stored, newest first, to anyone with `view reviews` whose scope covers the review's entries today; it shows nothing of the review or the reviewer. Each row names the review's entries for that; rows recorded before the entries were kept, for a review already gone by the upgrade, name none, and only users no scope limits see them. A reply changed outside the add-on adds a row with no user when a sweep or an import stores the change: a reply edited or written in Google's own tools, and a rejection of a reply Google had taken. A rejection that leaves the reply's text and time as they were is applied, and recorded, only by the import's second read of the list, since the sweep keeps the state it held where one read disagrees with it. A read waits for a send to the same review to finish, and stores the review without a row where the send takes longer than that wait, so the add-on's own sends have only their own rows. Text whose newest row shows it live on Google (sent, changed or rejected) adds no `changed` row. A review stored for the first time adds no row. A reply deleted in Google's own tools is cleared by the import alone: the first import run whose list read has no reply for a review that holds one only notes it, and a read in a later run that has none again clears the stored reply and adds a `deleted` row with no user. A read that has the reply again forgets the note, and nothing is cleared while the reply's newest row is less than an hour old, since Google's list can lag behind a send (that window is a cautious setting and has not been measured). The sweep never clears a reply. The note is kept in a table that needs `php artisan migrate`; until then a reply missing from Google stays stored. The sweep reads only reviews edited since its last pass and those missing from the list, so it finds a reply change on an older review only where Google moves the review's update time with the reply; the import reads every review.

## Importing existing reviews

With reviews switched on, `php artisan listings-management:import-reviews` reads the reviews already on every synced listing and stores them. `Notifications\ReviewListingLookup` names the location entry, and for a provider's listing the provider entry, of each Google location; the add-on binds one that matches store codes to published entries, and a site can bind its own instead. A location the lookup answers `null` for is left out and counted in the command's output. The account groups are those of the configured silos, in every mode, and the credentials are the `credentials` keys above.

The command lists the listings and queues the reading, so a queue worker has to be running. The job allows itself 300 seconds, so set the queue connection's `retry_after` higher than that. A `sync` queue reads everything inside the command, which fails with Google's message when a read cannot be made; the place is kept.

- Each listing keeps the next page to read. A run that stops, or that Google slows down, carries on from there: the job waits five minutes, or an hour when a day's quota is used up. A dropped connection or a failed sign-in is tried again after a minute, and after five such failures the job stops. Running the command again carries on an unfinished import.
- `--fresh` starts again. So does running the command once the last import has finished.
- `--report` shows each listing's counts and queues nothing: Google's total, the distinct reviews seen, those retained, those skipped because their version was purged (see [Data retention](#data-retention)), and those that cannot be stored because Google gives no star rating or time.
- A listing Google refuses, such as an unverified one, is recorded with the reason and the rest are read. A listing whose count differs from Google's is marked `count differs`, and both are logged as warnings when the import finishes.
- A listing Google refuses to answer for the moment (429, 500, 502, 503 or 504) goes to the back of the line. After five refusals in a row it is `failed` with Google's message; a used-up daily quota is not counted.
- An account group whose listings are refused is named and the others are imported; run `--fresh` once the cause is fixed. A rate limit, a dropped connection or a failed sign-in while listing them stops the run and leaves the last import in place, as does a run where an account group is refused and no listing is found.

A review edited since it was stored keeps its earlier text as a version of its own. A review deleted at Google is not removed by the import.

Reads can finish in any order. The latest edit stays current, and the reply keeps its own latest version, so an older read changes neither. A read with no reply leaves the stored one: only a confirmed deletion (`ReviewStore::deleteReply()`) clears it, which deleting a reply on the Listing reviews page does, and an import does once a later run confirms a reply is missing from Google (see the reply history above). No sweep calls it. A confirmed deletion is remembered for the storage limit, so a late read cannot bring the reply back. Where two list reads give one reply different moderation states, the import reads that listing's list again once its own pages are done and applies the state it finds.

## Keeping reviews in step

With reviews switched on, `php artisan listings-management:sweep-reviews` runs hourly and catches what a missed notification left behind. The first run of a UTC day starts that day's sweep and each later run carries on where the last stopped, so a rate limit or a page cap is made up the same day. `--pages=` sets the most pages read per run (200 by default) and `--report` shows where each listing stands without reading anything.

- **Recent updates.** Each listing is read newest first, back to the time the last finished sweep covered, including every review tied at that time on any page. New reviews are stored, and an edit or a reply is stored as a new version. The covered time moves forward only once the whole interval is stored. A rate limit, a page cap or a failed write leaves it where it was, and the next run resumes from the page it reached.
- **Removals.** The complete list is read, and each stored review it lacks is asked for by name. Only an answer that the review does not exist deletes it, with its versions and reviewer fields. A refusal of another kind, an incomplete list or a loss of access deletes nothing, and the review is counted as inconclusive in `--report`.
- A listing Google keeps failing on is given up for the day after five refusals, with the reason in `--report`, and tried again the next day.

## Performance metrics

With performance switched on, `listings-management:sync-metrics` runs once a day at 06:00 (the host's scheduler and a queue worker have to be running) and stores each synced listing's daily impressions, direction requests, call, website and message clicks, bookings and menu clicks. It uses the same `Transport` and `Notifications\ReviewListingLookup` as the review import, both bound by the add-on. The scheduled run is skipped while a credential is missing from the `Credentials` binding, so a site that binds its own `Client` with credentials from somewhere else binds `Credentials` too.

- A listing read for the first time gets every day Google still returns. Google was seen to keep about 18 months.
- Later runs start two weeks before the last day reached, so a day Google processes late or revises within that time is stored, and a missed run loses nothing. A day processed later than that needs `--backfill`.
- A listing Google refuses to answer for the moment (429, 500, 502, 503 or 504) goes to the back of the line, and is `failed` after five refusals in a row. A used-up daily quota is not counted.
- A day Google reports as zero stores no figure, and drops one stored earlier. A figure that comes back keeps its first stored date for [retention](#data-retention). Zeros older than 17 months are ignored, so a day Google no longer keeps does not erase what was stored.
- A listing whose reply lacks a metric or a day is `incomplete`: what came back is stored, and the next run asks again from the same place. A listing Google refuses is `failed` with the reason. Both are logged.
- `--backfill` asks again for every day, and `--report` shows where each listing stands.
- The job allows itself 300 seconds, so set the queue connection's `retry_after` higher than that.

## Listing statistics

With performance switched on, a user holding `view performance metrics` sees **Listings Statistics** under Listings Management in Tools in the Control Panel. The page charts listing impressions, website clicks, calls, direction requests and bookings for a date range, compares each with the period of the same length before it, and rolls the figures up by clinic, by service line and by listing. Each chart has a table of its days, and the page names what it counts.

- **Filters.** Clinic, provider, service line and listing type (location or provider listings) narrow every chart and rollup. The choices list only what the user may see: the same entry scope as reviews applies, so a user sees a listing when either of its entries is in their scope.
- **What a number is.** A listing's figure is Google's value for that listing. A clinic is its location listing plus its providers' listings there. A provider is the sum of their listings, and the system total is every listing in scope. A person who sees two listings counts twice, so impressions are listing impressions and not people.
- **Service lines.** A provider's listing takes the service lines named in the provider's `content.service_line_field` field and a location's listing those of the location. A value naming an entry takes that entry's title, and any other value is written out as words. A listing is counted in each of its service lines, so the groups overlap and do not add up to the total, and a listing with no value shows under "No service line". A line titled "None." is a group of its own.
- **Days that are not final.** Google settles a day's figures over about a week. A day newer than seven days, or newer than a listing's last read, is marked, left out of the totals and not drawn as zero.
- **Coverage.** Under the totals the page says which listings and days the figures cover, for the listings the user can see. A day with no figure counts as a zero only where Google answered every metric for that listing and day. A listing not read yet, one whose read failed and one whose days expired under the retention limit leave a gap, named by day, and the total is marked partial. When either period is not covered in full the change from the previous period is not shown. A download carries the same sentences after its rows, so a file opened later, with or without rows, still tells a missing figure from a zero.
- **Export.** A user holding `export performance metrics` also sees an export link that downloads the page's range and filters as a CSV file: one row for each listing, day and measure, with a header row. Adding `rollup=1` to the export address gives one row for each day and measure instead, summed over the listings the user may see, which matches the page's totals. The file holds only days Google has finalized and only listings the user may see. A text cell that starts with `=`, `+`, `-` or `@` is written with a quote in front of it so a spreadsheet shows it as text. The rows are written as they are read, so a long range does not load the whole file into memory.
- **The entries of each listing** are recorded when the metrics run plans its listings, so a listing shows no clinic or provider until the next run. The page names listings not read yet.

## Listing reviews

With reviews switched on, a user holding `view reviews` sees **Listings Reviews** under Listings Management in Tools in the Control Panel: the stored reviews in that user's scope, newest first, 25 to a page, with the reviewer's display name, rating, text and any reply.

- **Filters.** Location, provider, rating, reply state (none, replied, waiting for Google, rejected), acknowledgement, whether a reply is needed and the dates the review was written.
- **Acknowledging and flagging.** A user holding `acknowledge reviews` can mark a review acknowledged, and one holding `flag reviews as needing a reply` can set or clear that a reply is needed. With nothing set, a review with no reply needs one.
- **Replying.** A user holding both `create review replies` and `send review replies` can write, edit and delete a reply, up to 4096 bytes. Before every send the page shows a warning and a checklist that must be confirmed, and each confirmation is recorded with the user, the time and a hash of the reply. The record holds no text and does not expire with the review. The wording is in the add-on's `lang/en/reviews.php` and is owned by compliance.
- **What is needed to reply.** The review sweep or import has to have recorded which Google account the listing belongs to, and the write rules for the silo apply: a silo that is off or a dry run, or a site that is not the production host, sends nothing and the page says why.

## Data retention

Switching on reviews or performance loads that feature's database tables (run `php artisan migrate`), adds two settings to the add-on's settings page in the Control Panel, and schedules `listings-management:purge` hourly. The host's scheduler has to be running for the purge to happen. Switching a feature off, one or both, does not stop expiry: its table stays, and the purge keeps applying the last saved limit to it. With both off, the settings page is hidden, so switch a feature on to change the limit. A site that never switched either on gets no tables, and the scheduled purge is skipped. Where the database cannot be reached, the scheduled run is skipped too, and the log records that once a day.

Changing the limit takes a site-wide administrator permission, read as Statamic's standard check on add-on settings. The settings page, and a direct save to it, are open to super users and to roles with **Configure Addons** (`configure addons`) or this add-on's **edit settings** permission (`edit uams-web/aether-listings-management settings`). Permissions over entries, reviews or reports do not grant it.

| Setting | Default | Effect |
| --- | --- | --- |
| Limit how long Google data is stored | on | Data fetched from the Google APIs is deleted once it has been stored long enough. Off, nothing is purged and nothing is refused. |
| Days to keep | `30` | Shown while the limit is on. A whole number of at least 1, with no upper limit. Anything else reads as 30. |

- The limit covers reviews, their earlier versions and replies, and daily metrics. It does not cover what people record about a review: the unsent reply and the assignments go when the review's last version does, and the [reply history](#reply-history) follows its own setting and records why the work stopped.
- The days count from when a copy was first stored. Fetching it again does not restart the count.
- A copy is one version of a review, told apart by when its author last changed it, or one metric value for a location, metric and day. A new reply, a changed reviewer name or photo, or a revised metric value updates the stored copy and keeps its date. A reply kept on a later edit of the review without being read again with it expires when the copy it came from would have.
- A purged copy is not stored again while the limit is on, even when Google still returns it. The add-on keeps a one-way hash to recognize it. An edited review is a new copy and is stored.
- Google's [Business Profile API policies](https://developers.google.com/my-business/content/policies) speak of 30 calendar days. A longer window, or no limit, is the site owner's call.

Reviews are fetched by [the review import](#importing-existing-reviews), and metrics by [the metrics run](#performance-metrics).

## Silos

A silo is one brand's pair of Google account groups: one for provider listings and one for location listings. A silo is the only writer to those two groups.

```php
'silos' => [
    'uams' => [
        'brand' => null,
        'accounts' => [
            'provider' => 'accounts/111',
            'location' => 'accounts/222',
        ],
    ],
],
'modes' => [
    'uams' => 'dry-run',
],
```

- `brand` is the slug of the brand organization a location chooses, or `null` for the default brand, which is what a location whose brand toggle is off carries.
- A silo missing one of its account groups is kept, and the run reports the missing group (`Silo uams has no provider account group`) instead of acting as if the silo did not exist.
- The first silo whose `brand` matches serves that brand.
- `title_brand` (optional) is the name a provider listing's title leads with, as `<title_brand> - <provider> - <location>`. Without it, or blank, the title leads with `UAMS Health`.
- `location_prefix` (optional) is the prefix a location's title takes where the location's prefix toggle is on, as `<location_prefix> - <location>`. Without the key, the prefix is `UAMS Health`; set to an empty string, the silo never prefixes a location, whatever the toggle says.

## Modes

| Mode | What a run does |
| --- | --- |
| `off` | Nothing. The silo's skips are not logged. |
| `dry-run` | Decides and logs every action, and writes nothing. |
| `live` | Writes, on the production host only. Anywhere else the silo runs as `dry-run`. |

## Mapping

`mapping` names the entry field each value is read from. Set a handle to `null` to leave that part out. Where a key lists several handles, they are read in order and the first with text is used.

### `mapping.location`

| Key | Default handle | Used for |
| --- | --- | --- |
| `street`, `facility`, `facility_level`, `suite` | `resolved_street_address`, `resolved_facility_name`, `resolved_facility_level`, `resolved_suite` | The address lines, in that order. |
| `city`, `state`, `postal_code` | `resolved_city`, `resolved_state`, `resolved_postal_code` | The rest of the address. |
| `map` | `resolved_map` | The coordinates, a value with `lat` and `lng`. |
| `phone` | `phone` | The primary phone number. |
| `categories` | `google_business_profile_categories` | The categories. |
| `description` | `short_desc`, then `about` | The description. |
| `prefix` | `google_business_profile_prefix_query` | The toggle that prefixes the title with the silo's `location_prefix` (`UAMS Health - ` unless the silo says otherwise). |
| `exclude` | `google_business_profile_exclude_query` | The toggle that excludes the location. |
| `exclude_providers` | `google_business_profile_exclude_providers_query` | The toggle that excludes the location's providers. |
| `brand_query`, `brand` | `brand_organization_query`, `brand_organization` | The brand toggle and the brand chosen. |
| `regular_hours`, `hours_variable` | `regular_hours`, `hours_variable_query` | See [Hours](Hours.md). |
| `special_hours` | `special_hours` | See [Hours](Hours.md). |
| `cover_photo`, `other_photos`, `wayfinding_photo` | `featured_image`, `gallery_image`, `wayfinding_image` | See [Photos](Photos.md). |
| `photos_override`, `cover_photo_override`, `other_photos_override`, `wayfinding_photo_override` | `image_parent_override_query`, `featured_image_parent_override_query`, `gallery_image_parent_override_query`, `wayfinding_image_parent_override_query` | The toggles that let a child location use its own image instead of its parent's. |
| `attributes` | four radio fields: `google_business_profile_has_wheelchair_accessible_entrance`, `..._has_wheelchair_accessible_restroom`, `..._has_restroom` and `..._requires_appointments` | Business Profile attributes `has_wheelchair_accessible_entrance`, `has_wheelchair_accessible_restroom`, `has_restroom` and `requires_appointments`, each answered true, false or not applicable. |
| `attributes_when_on` | `telemed_query` mapped to `has_video_visits` | A toggle that sets an attribute true when on and gives no answer when off. |

### `mapping.provider`

| Key | Default handle | Used for |
| --- | --- | --- |
| `name` | `full_name_with_credentials` | The name in the listing's title. |
| `short_name` | `display_name_short_with_prefix` | The name in the fallback description. |
| `clinical_title` | `clinical_title` | The title in the fallback description. |
| `categories` | `google_business_profile_clinical_category` | The categories. |
| `description` | `bio_clinical_short`, then `bio_clinical` | The description. |
| `exclude` | `google_business_profile_clinical_exclude_query` | The toggle that excludes the provider. |
| `cover_photo` | `portrait_wide` | The cover photo. |

### Other mapping keys

| Key | Default | Effect |
| --- | --- | --- |
| `logo` | empty | The public address of the logo every listing gets. Empty sends no logo. |
| `default_categories` | `provider` is `doctor`, `location` is `medical_clinic` | The Google category ID a listing gets when its entry chooses none. |
| `tracking` | `utm_source` is `google`, `utm_medium` is `gmb`, `utm_campaign` is `clinical`, `utm_term` is `{kind}`, `utm_content` is `profile`, `utm_specs` is `{store_code}` | The query added to each listing's website. `{kind}` becomes `provider` or `location`, and `{store_code}` the listing's store code. |

See [Listing fields](Listing-fields.md) for what each part does to a listing.
