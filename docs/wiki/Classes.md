Everything the add-on ships is in the `UAMSWeb\Aether\People\ListingsManagement` namespace. The service provider registers the `aether-listings-management` configuration and the Control Panel assets. It registers the listing sync and retention purge commands when the add-on boots. With the sync enabled, it adds the entry listeners, settings, activity log, and `manage listing sync` permission. `ControlPanel\Screens` lists the four screens, in navigation order, with the permission each asks for, and answers which of them a user may open and the feature switches have registered. The provider builds the Listings Management item in Tools from it, and `Http\Controllers\ListingsManagementController` is the landing screen the item opens. The dashboard widget is available to configure and appears only when the sync is enabled and the user has permission. [Listing sync](#listing-sync) covers the sync classes, and [Storage](#storage) covers the review and performance switches.

Nothing in them reads Laravel's configuration or touches the network by itself: the settings are passed in, and a `Transport` sends each request. The add-on binds a transport and a quota store backed by Laravel (see [Listing sync](#listing-sync)).

| Class | What it is for |
| --- | --- |
| `Credentials` | The OAuth client ID, client secret and refresh token. The values are marked sensitive, so a stack trace does not print them. `isComplete()` says whether all three are present. |
| `Transport` | The one way the client reaches the network: `send(method, url, headers, body)` returns an `HttpResponse`. A request that could not be made is status 0 with the reason as the body. |
| `HttpResponse` | A status and a raw body. |
| `Client` | The Google Business Profile client. Signs in with the refresh token, reads account groups, listings, categories, attributes, the attributes a listing accepts and the categories of its photos, and writes a listing's fields, a new listing, a listing's attributes and a photo. It never deletes, and never logs or returns a credential. |
| `ApiException` | A failed Google call. The message carries the HTTP status and Google's message only. |
| `RateLimitedException` | A subclass of `ApiException` for HTTP 429, 500, 502, 503 or 504. Its `daily` property is true when Google refused creates for the rest of the day. |
| `Silos` | The silos and their modes, read from configuration with `Silos::fromConfig()`. Answers which silo serves a brand, which account group holds a kind, which silo owns a group, and the mode a silo actually runs in. |
| `Mode` | `off`, `dry-run` or `live`. `Mode::effective()` caps a live silo at a dry run off production, and `Mode::isProductionHost()` compares the current host with `production_host`. `ProductionCheck` adds the marker file and says why a run is not production; `Silos`, the commands, the Listings Sync page and the dashboard widget name that reason where a live silo runs as a dry run. |
| `Kind` | `provider` or `location`. |
| `EntryData` | One entry's values as plain data for the mapper: slug, title, absolute URL, field values and a child location's parent. |
| `FieldMapper` | Turns entries into `SyncItem`s. See [Listing fields](Listing-fields.md). |
| `SyncItem` | One listing the content asks for: store code, kind, silo, whether it is excluded, the fields and attributes it states, its photos and the photo addresses already sent. |
| `Photo` | One photo: where it goes (`LOGO`, `COVER` or `ADDITIONAL`) and its public address. |
| `ListingIndex` | Every listing the credentials can see, by store code, with the group each was found in. `ListingIndex::fromClient()` reads them through the client. |
| `ListingDiff` | Which fields and attributes differ from the content, after normalization. |
| `RegularHours`, `SpecialHours` | Turn the hours rules into Business Profile periods. See [Hours](Hours.md). |
| `Sync` | Decides and, where the silo is live, carries out one action per item. See [Outcomes and actions](Outcomes-and-actions.md). |
| `Action`, `Outcome` | What was decided, and the record of it for the activity log. |
| `CreateQuota` | Google's daily create limit and the budget kept below it. |
| `CreateQuotaStore`, `InMemoryCreateQuotaStore` | Where the quota keeps its pause and counts. The in-memory store lasts one run; the container is given `Laravel\CacheCreateQuotaStore`, which outlives a job. |
| `StoreCodeComparison` | Lists the store codes the content and the existing listings do not share. See [Store codes](Store-codes.md). |
| `Values` | Narrowing for values read from decoded JSON and entry data. Internal. |
| `ReviewsGateway`, `V4ReviewsGateway` | Read a listing's reviews a page at a time, the reviews of up to 50 listings in one call or one review, and post or delete a reply. Returns `Review`, `Reviewer`, `ReviewReply` and `ReviewPage`. |
| `Replies\ReviewReplies`, `Replies\RetryReviewReply` | Post, replace and delete a review's public reply. A reply over 4096 bytes, an empty one or a malformed review name is refused before any request. The reply's moderation state and policy violation are read back from the review list and stored on the review. Each refusal returns a `ReplyResult` a person can read, an unverified listing included, and a rate-limited attempt is queued again with a growing wait, six attempts at most, on the `reviews.queue` connection and queue. Where that connection runs jobs at once or drops them, nothing is queued and the result says the change was not sent. Every attempt, a queued retry's included, asks `WriteGate` first and ends as `blocked`, with nothing sent, unless exactly one silo owns the review's account group and that silo is live on the production host. Each change takes the next number from `ReplyRequests` and runs under a per-review lock, so changes to one review's reply are sent in order. A queued retry keeps its number and is dropped, with a logged reason, when a later change replaced it, when the review is no longer stored, or when the user who asked no longer passes `ReviewPolicy::replyDirectly()`, which is read again from the review as it is now. |
| `NotificationsGateway` | Read and set an account's `NotificationSetting`: the Pub/Sub topic and the notification types. |
| `PerformanceGateway` | A listing's daily metrics, one or several at a time, and the monthly search terms (`SearchKeywordPage`, `SearchKeyword`). Google leaves a zero out, so a day without a value is 0. |
| `ReadBudget` | Keeps one API's reads under a number a minute and retries a refused read after a pause. It never counts against `CreateQuota`. A gateway makes its own; share one where several gateway objects read the same API. |

## Listing lookup

Use `Client::listingIdentity()` to read a Google listing's name and store code. Use `Client::listingIdentitiesForStoreCode()` to find every exact match in one account group. The lookup follows every page and checks letter case. Both methods only read listing data.

`Notifications\ReviewListingLookup::entriesFor()` matches a review to its clinic and, where applicable, its provider. The add-on binds `Listings\EntryReviewListingLookup`; a site can bind its own. Return `null` for an excluded, unowned, unmatched or ambiguous listing. Use `Silos::owners()` to check for a single account owner and `FieldMapper::locationExcluded()` or `FieldMapper::providerExcluded()` to apply the same exclusions as the sync.

## Listing sync

See [Syncing a saved entry](Configuration.md#syncing-a-saved-entry).

| Class | What it is for |
| --- | --- |
| `Listings\DispatchListingSync`, `Listings\SyncListingEntry` | With the sync switched on, the listener for entry saves and publications, and the job it queues. |
| `Listings\QueueAllListings` | `queue()` queues every published location and provider, spaced out. |
| `Listings\ListingSyncQueue`, `Listings\SyncStep` | The configured queue, and what a run did with one listing. Internal. |
| `Console\SyncListings` | `php please listings-management:sync`. |
| `Listings\ListingRecords`, `Laravel\FileListingRecords` | What the sync keeps about the listings it has written: the name Google gave each, whether it is yet to appear in the inventory, and the photo addresses sent. `FileListingRecords` keeps them in a file under storage, so a cache clear does not reach them, and takes over what an earlier version left in the cache on first use. |
| `Listings\OrphanListings`, `OrphanRecords`, `FileOrphanRecords` | `check()` records which listings no published entry stands behind and reports each with its cause and days left; `close()` closes those past 14 days (a dry run only logs). `OrphanRecords` keeps where each listing came from and when each orphan was first found; `FileOrphanRecords` keeps them in a file under storage. `ListingCloser` writes the closure and never deletes. |
| `Listings\ListingSyncRunner` | `run($entryId)` syncs one saved entry, one run at a time. A run whose inputs have not changed since a settled one makes no request. |
| `Listings\ModeStore` | The modes saved in the Control Panel. The container is given `Laravel\FileModeStore`. |
| `Listings\ActivityLog` | What runs did, and the listings that need a person. The container is given `Laravel\FileActivityLog`. |
| `Dashboard\ListingSyncWidget` | The `listing_sync` dashboard widget. |
| `Listings\SyncOverview`, `Listings\SyncBackoff`, `Laravel\QueuedSyncJobs` | What the widget shows: the figures, when a refused run tries again, and the sync's jobs on the queue. Internal. |
| `Access\Permissions::MANAGE_SYNC` | The permission that opens the sync's Control Panel pages. |
| `Listings\ListingSyncEntries` | The listings a saved entry asks for: a location, its child locations and the providers at each, or a provider at each of their locations. |
| `Listings\ListingEntryMatcher` | The published entry or entry pair behind one Google store code, or null where it is not exactly one. |
| `Listings\EntryReviewListingLookup` | The `ReviewListingLookup` the add-on binds. |
| `Listings\ProviderEligibility`, `Listings\SpecialHoursSource` | The two contracts a site may bind. `Listings\EveryProviderQualifies` is the rule where it binds none. |
| `Listings\ContentSettings` | The `content` settings: collections, the provider's locations field, the public site and its production address. |
| `Listings\FieldList` | Reads a field value as a flat list. Internal. |

The provider binds `Client`, `Silos`, `ListingEntryMatcher`, `ListingSyncEntries`, `ProviderEligibility` and `ReviewListingLookup`, each only where the site has not.

## Access

These are in `Access\`. See [Review and statistics access](Configuration.md#review-and-statistics-access).

| Class | What it is for |
| --- | --- |
| `EntryScope` | Version 1 of the interface the site binds: `entryIds($user)` returns the entries a user may act on, or null for no limit, and `allows($user, $entryId)` answers for one. The two must agree. |
| `InMemoryEntryScope` | A list of entry ids for each user, for tests. |
| `Access` | Applies the scope: `covers()` for one listing, `limit()` for a query, `isUnconfigured()` for the message to show. |
| `ReviewPolicy` | The gate's answers for a `StoredReview`: `viewAny`, `view`, `draftReply`, `approveReply`, `sendReply`, `replyDirectly`, `acknowledge`, `flag` and `manageTemplates`. Registered while reviews are on. |
| `ReviewQuery` | `visibleTo($user)`: the latest version of each review the user may see. Every review list, search, count and export starts from it. |
| `Permissions` | Internal: registers the permissions. |
| `Reviews\ReviewList`, `Reviews\ReviewFilters` | A page of the reviews a user may see, narrowed by the filters read from a request, and the location and provider choices. |
| `Replies\ReplyHistory` | The record of each step a reply takes, with its text, the user and the time. Rows are only added, and purged only where the days to keep them are set. Each row names its review's entries, which decide who reads it once the review is gone. |
| `Replies\ReplyChanges` | Stores each review the sweep and the import read, under the lock the add-on's own sends take, and records with no user a reply edited or written in Google's own tools (`changed`) and one Google rejected after taking it. A `changed` row is skipped where the history's newest row already shows the text live on Google, and a `rejected` row where that row is the same rejection. For an import read it also notes a stored reply the list leaves out and, once a read in a later run leaves it out again and the newest row is older than `SEND_WINDOW_SECONDS`, clears it with a `deleted` row. |
| `Replies\ReplyCloseout` | Called as a review's last version is deleted: deletes its unsent reply and assignments, records why (expired or removed), and stops any retry queued before then. |
| `Reviews\ClosedReviewHistory` | A page of the reply history of reviews no longer stored, limited by the user's scope against the entries the rows name. |
| `Reviews\ReviewAssignments` | Who a review, or its reply's approval, is assigned to. |
| `Replies\ReplyGuardrail` | The warning and checklist shown before a reply is sent (worded in `lang/en/reviews.php`, owned by compliance), and the record that a person acknowledged them. The record keeps hashes, not text. |
| `Replies\ListingAccounts` | The Google account of a stored listing, as the review sweep or import recorded it. |

`Http\Controllers\ReviewsController` is the Listings Reviews page and the reply history of deleted reviews.

## Storage

These are in `Storage\`. The provider binds the database stores only while the matching switch is on, and the settings reader always, each only where the site has not bound its own. See [Data retention](Configuration.md#data-retention).

| Class | What it is for |
| --- | --- |
| `ReviewStore`, `DatabaseReviewStore`, `InMemoryReviewStore` | Review versions and workflow state. `save()` accepts reads in any order, through `ReviewMerge`; `deleteReply()` records a confirmed reply deletion; `conflicts()` and `resolveReply()` settle a doubted moderation state; `delete()` removes one review entirely; `purge()` removes expired versions. The in-memory store is for tests. |
| `MetricStore`, `DatabaseMetricStore`, `InMemoryMetricStore` | One figure per location, metric and day, and the days Google answered every metric for, which is how a day with no figure is told from a day never read. Coverage expires with the figures, and a purged day is not covered again while there is a retention limit. |
| `StoredReview`, `ReviewState`, `DailyMetric` | The values the stores take and return. `ReviewState::awaitsReply()` says whether a review still wants a reply. |
| `RetentionPolicy`, `RetentionSettings` | How many days a copy is kept, or no limit. `RetentionSettings` reads the Control Panel settings. |
| `ReviewMerge`, `CopyHash`, `Timestamps`, `Models\` | Internal: which observation of a review wins, the name a purged copy is recognized by, the column form of times and the table records. |

`Console\PurgeExpiredData` is the `listings-management:purge` command.

## Review import

See [Importing existing reviews](Reviews.md#importing-existing-reviews).

| Class | What it is for |
| --- | --- |
| `Notifications\ReviewListingLookup` | `entriesFor($location)` returns the entries of a synced Google location, or null for one that is excluded, unowned, unmatched or ambiguous. |
| `Import\ReviewImport` | `plan()` finds the synced listings, `read()` reads and stores a number of pages, and `results()` gives each listing's counts. |
| `Import\ReviewSweep` | `start()` begins a day's sweep, `read()` carries it on a number of pages, and `results()` gives each listing's covered time and counts. |
| `Import\ReviewMapper` | Turns a Google review into the version the store keeps; the import and the sweep share it. |
| `Import\Plan`, `Import\ListingResult` | What a plan found, and where one listing stands. |
| `Import\ImportReviews` | The queued job that carries the import on. |
| `BusinessProfile\UnavailableException` | An `ApiException` for a call that got no answer about what it asked: nothing was sent, or the sign-in failed. |
| `BusinessProfile\WriteGate`, `BusinessProfile\WriteDecision` | Says whether a change to a Google account may be sent from this host: `forReply()` for a reply and `forNotificationSetting()` for the account's notification setting. It allows only an account group that exactly one silo claims, when that silo's effective mode is `live`. An account no silo claims, one two silos claim (whichever order they are configured in and whichever is live), a silo that is off or a dry run, and any host that is not the production host are blocked, with a reason a person can read. |
| `Notifications\NotificationSetup`, `Notifications\SetupResult`, `Notifications\SetupStatus` | Point an account's review notifications at the configured topic without disturbing other subscribers. It reads the account's setting first, adds only the missing `NEW_REVIEW` and `UPDATED_REVIEW` types and keeps every other type, leaves an account that names another topic alone and reports the conflict, and writes nothing when the setting is already as wanted. A write asks `WriteGate::forNotificationSetting()` first, and the setting is read back and compared before the result says it was added. Turning intake off never calls it, so the account's setting stays for other subscribers. Pulling and acknowledging events, and provisioning the topic and subscription in Google Cloud, are not part of it. |

`Console\SweepListingReviews` is the `listings-management:sweep-reviews` command. `Console\ImportListingReviews` is the `listings-management:import-reviews` command. With reviews on, the provider also binds `ReviewsGateway` and `ReviewImport`, each only where the site has not.

## Performance metrics

See [Performance metrics](Performance-metrics.md#the-daily-metrics-run).

| Class | What it is for |
| --- | --- |
| `Performance\MetricSync` | `plan()` marks every synced listing to be read, `read()` reads and stores a number of them, and `results()` says where each stands. |
| `Performance\MetricPlan` | What a plan found. |
| `Performance\SyncMetrics` | The queued job that carries the run on. |
| `Performance\PerformanceReport` | `build()` gives the dashboard's charts, comparison and roll-ups for a range, filters and user, one total per owner and no combined total where the listings belong to more than one owner, and `rows()` the daily rows an export holds, each with its owner. |
| `Performance\PerformanceExport` | Writes statistics rows as CSV a row at a time: `write()` the header and rows to a stream, `rollup()` the totals of each day, owner and measure, and `safe()` a cell so a spreadsheet reads it as text. |
| `Performance\PerformanceQuery` | The range and filters a person chose, read from a request. |
| `Performance\ListingDirectory`, `Performance\EntryListingDirectory`, `Performance\ListingInfo` | The synced listings with their entries, names, service lines and owner (the silo whose account groups the listing is read under). The add-on reads them from the entries; a site can bind its own directory. |
| `Import\SyncedListings` | The listings of every silo's account groups that the site matches to an entry. The review import uses it too. |

`Http\Controllers\PerformanceController` is the Listings Statistics page. `Console\SyncPerformanceMetrics` is the `listings-management:sync-metrics` command. With performance on, the provider also binds `PerformanceGateway` and `MetricSync`, each only where the site has not.

## What the site supplies

- The Google credentials, the account groups for each silo, and the collection handles. See [Configuration](Configuration.md).
- A queue worker for the listing sync, review import, or metrics jobs the site enables.
- `Listings\ProviderEligibility` to apply the site's eligibility rules and `Listings\SpecialHoursSource` to supply holiday hours and closures.
- Shared cache storage for the create quota and the settled fingerprints, and persistent storage for the saved modes, the activity log, and the listing names and sent photos.
