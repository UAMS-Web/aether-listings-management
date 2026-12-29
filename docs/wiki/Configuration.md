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
| `production_host` | host name | `BUSINESS_PROFILE_PRODUCTION_HOST`, else empty | The host a live silo writes from. Anywhere else a live silo runs as a dry run. Empty means no host is production, so nothing is ever written. Compared without letter case. The host alone is not enough: see `production_marker`. |
| `production_marker` | path | `BUSINESS_PROFILE_PRODUCTION_MARKER`, else empty | The path of a file outside the site's folder whose first line is the folder the live site is in, or a folder above it (for a deploy that makes a folder each time). A live silo writes only where the host matches and this file names the site's folder. A copy of the site that keeps the production `APP_URL` and credentials does not carry the file, or finds one that names another folder, so it runs as a dry run. A file inside the site's folder is refused, because a copy carries it. Every server that runs the site, its queue worker or its scheduler needs the file. A copy of a whole disk carries the file too and is not told apart. Read on each run, never from a cached configuration. |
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
| `state_path` | directory | `storage/statamic/listings-management` | Persistent storage for saved modes, the activity log, and the listing names and sent photos. |
| `reviews.enabled` | boolean | `BUSINESS_PROFILE_REVIEWS_ENABLED`, else `false` | Switches on review storage. See [Data retention](#data-retention). |
| `reviews.approval` | boolean | `BUSINESS_PROFILE_REVIEWS_APPROVAL`, else `false` | Makes every reply take the [approval path](Review-replies.md#reply-approval). |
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
- **What to set**, under the status, where a silo set to **Live** runs as a dry run because the run is not production and this may be the live site: the line to write in the marker file.
- **Creates sent by this site** today against `create_budget`, and on each of the last seven Pacific days. Google reports no remaining quota to this integration, so the Google Cloud console is the authority.
- **The queue:** the sync jobs ready now and delayed, and a count for each of the next 24 hours. It is read from a `database` or single-server `redis` queue; on any other driver it says the queue cannot be counted.
- **The last 24 hours:** how many log entries are creates, updates, reviews or errors, so a listing logged more than once counts each time, each linking to the log filtered to that action. A dry run counts what it would have done.

The widget makes no call to Google and does not refresh itself.

The saved modes, the log and the listing records are files in `storage/statamic/listings-management`, or in the directory `state_path` names. The listing records (`listings.json`) hold the name Google gave each listing the sync wrote, whether it is yet to appear in Google's inventory, and the photo addresses sent to it. A deploy has to keep that directory, and servers that do not share storage each keep their own: bind `Listings\ModeStore`, `Listings\ActivityLog` and `Listings\ListingRecords` to keep them elsewhere. While the saved modes cannot be read, every silo is off. The web server, the queue worker and the scheduler all need to read and write that directory, as they do the rest of `storage`. A run that cannot reach Google at all leaves each of its listings in error.

`Listings\QueueAllListings::queue()` queues every published location and provider, spaced so that no more than `sync.per_minute` jobs (4 by default) start in a minute. Each of those jobs checks Google even where nothing changed here since the listing was last settled. It returns how many entries the pass covers, 0 with every silo off, or null where the queue connection keeps no jobs. An entry still waiting from an earlier pass is not queued again, and a save is queued as usual while a pass is waiting.

The job calls `Listings\ListingSyncRunner::run($entryId)`, which syncs the listings of one location or provider entry and can be called directly. It returns the time to run again when another run holds the lock or Google has paused creates, and null when there is nothing left to do, and it throws `RateLimitedException` for a failure to retry. The add-on binds what reaches Google and what keeps the create count, so a site binds neither:

- `Transport`: `Laravel\HttpClientTransport`, which sends through Laravel's HTTP client, waits 5 seconds to connect and 20 for a reply, and follows no redirect.
- `CreateQuotaStore`: `Laravel\CacheCreateQuotaStore`, which keeps the day's count and any pause in the default cache. Use a cache that every worker shares and that a deploy does not clear.
- `Credentials`: read from the `credentials` keys. With one missing, nothing is sent to Google.

A binding of the site's own replaces each. Two more bindings are optional:

- `Listings\ProviderEligibility` says which providers get listings. **With none bound, every published provider is eligible.**
- `Listings\SpecialHoursSource` gives a location's holiday hours and temporary changes, merged with any closures that apply to it. It receives the entry and what its mapped special hours field holds. **With none bound, no special hours are written**, and what Google holds is left as it is.

## Review and statistics access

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

## Reviews, replies and statistics

Each feature has its own page:

- [Reviews](Reviews.md): the Listings Reviews screen, the review import and the hourly sweep.
- [Review replies](Review-replies.md): writing, approving, sending and recording a reply, reply templates, assignment and the reply history.
- [Performance metrics](Performance-metrics.md): the daily metrics run, the Listings Statistics screen and the CSV export.
- [Review notification setup](Review-notification-setup.md): the Google Cloud resources for review notifications.
- [Google facts](Google-facts.md): what was confirmed about Google's APIs, and where.

## Data retention

Switching on reviews or performance loads that feature's database tables (run `php artisan migrate`), adds two settings to the add-on's settings page in the Control Panel, and schedules `listings-management:purge` hourly. The host's scheduler has to be running for the purge to happen. Switching a feature off, one or both, does not stop expiry: its table stays, and the purge keeps applying the last saved limit to it. With both off, the settings page is hidden, so switch a feature on to change the limit. A site that never switched either on gets no tables, and the scheduled purge is skipped. Where the database cannot be reached, the scheduled run is skipped too, and the log records that once a day.

Changing the limit takes a site-wide administrator permission, read as Statamic's standard check on add-on settings. The settings page, and a direct save to it, are open to super users and to roles with **Configure Addons** (`configure addons`) or this add-on's **edit settings** permission (`edit uams-web/aether-listings-management settings`). Permissions over entries, reviews or reports do not grant it.

| Setting | Default | Effect |
| --- | --- | --- |
| Limit how long Google data is stored | on | Data fetched from the Google APIs is deleted once it has been stored long enough. Off, nothing is purged and nothing is refused. |
| Days to keep | `30` | Shown while the limit is on. A whole number of at least 1, with no upper limit. Anything else reads as 30. |

- The limit covers reviews, their earlier versions and replies, and daily metrics. It does not cover what people record about a review: the unsent reply and the assignments go when the review's last version does, and the [reply history](Review-replies.md#reply-history) follows its own setting and records why the work stopped.
- The days count from when a copy was first stored. Fetching it again does not restart the count.
- A copy is one version of a review, told apart by when its author last changed it, or one metric value for a location, metric and day. A new reply, a changed reviewer name or photo, or a revised metric value updates the stored copy and keeps its date. A reply kept on a later edit of the review without being read again with it expires when the copy it came from would have.
- A purged copy is not stored again while the limit is on, even when Google still returns it. The add-on keeps a one-way hash to recognize it. An edited review is a new copy and is stored.
- Google's [Business Profile API policies](https://developers.google.com/my-business/content/policies) speak of 30 calendar days. The 30-day default rests on that content-storage text, as recorded in [UAMS-Web/aether-listings-management#169](https://github.com/UAMS-Web/aether-listings-management/issues/169), and the settings page says so beside the limit. A longer window, or no limit, is the site owner's call, made knowing that basis.
- The export of the statistics page is for authorized UAMS staff analyzing the data for internal use, and a downloaded file is not to be passed outside UAMS. See [Performance metrics](Performance-metrics.md).

Reviews are fetched by [the review import](Reviews.md#importing-existing-reviews), and metrics by [the metrics run](Performance-metrics.md#the-daily-metrics-run).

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
| `types`, `service_areas` | `location_types`, `service_areas` | The location's types, read for the `mobile-unit` term, and the grid of places a mobile unit serves (`name` and `place_id` per row). See [Service-area listings](Outcomes-and-actions.md#service-area-listings). |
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
