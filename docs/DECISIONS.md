# Decision log

The canonical record of **why** this repository is the way it is: the reasoning and the **rejected alternatives** behind decisions that have closed. It is the guard against silently reopening a settled decision.

**Consult it before acting.** Before proposing a change, reopening a question, or picking an approach, check here first: the path under consideration may already be a decided-and-recorded one, or an explicitly rejected one. If it is, follow the record (or make the case to revisit it); do not quietly re-decide.

**When a seam closes, record the verdict in both places.** Capture the *what*, *why* and rejected alternatives **here** (the cross-ticket index) **and** in the GitHub issue's `## Decision` section (the per-ticket record), keeping the two in sync. This file does not replace the issue tracker, which stays the system of record for a single ticket's status.

See the [`design-decision-forks`](../.claude/rules/design-decision-forks.md) rule for how a fork is surfaced and driven to resolution before its verdict lands here.

## How to add an entry

Oldest first, one entry per closed decision, so **a new entry is appended to the end of the file**. Keep it terse; the issue carries the depth. Each entry is preceded by exactly one blank line, which `.claude/skills/decision-log/scripts/check-decision-log-order.mjs` enforces along with the date order. The file is marked `merge=union` in `.gitattributes`, so two branches that each append an entry merge without a conflict.

```markdown
## YYYY-MM-DD: <short decision title> (<#issue or area>)

**Decision.** <what was decided, in a sentence or two>

**Why.** <the reasoning that settled it>

**Rejected.** <the alternatives considered, and why each lost>

**Companion.** <link to the GitHub issue holding the full reasoning>
```

---

## 2026-10-14: Started from the add-on template (repository setup)

**Decision.** This repository started from `UAMS-Web/statamic-addon-template` at `197c764`, the template's `main` tip when it was created. It carries no synced files (`.agents/`, `.claude/`, `.cursor/`) and no `LICENSE`, and `composer.json` has no `license` field.

**Why.** The shared rules and skills reach a repository by onboarding it to the sync in `UAMS-Web/uams-claude-skills`, not by copying a snapshot that goes stale. The license waits on the general decision from UAMS legal in `UAMS-Web/uams-statamic#261`.

**Rejected.** Snapshotting the synced files into the template: every new add-on would begin with a stale copy that conflicts with its first sync pull request. Copying a license from an existing add-on: legal has not decided which license applies.

**Companion.** `UAMS-Web/uams-statamic#261`.

## 2026-11-12: The add-on goes to Packagist on MIT, ahead of UAMS legal's decision (repository setup)

**Decision.** The operator decided on 2026-11-12 that `uams-web/aether-listings-management` is published on Packagist and licensed MIT (`LICENSE`, `"license": "MIT"`), following `UAMS-Web/aether-redirects`, ahead of `UAMS-Web/uams-statamic#261`. The package is listed and tagged (`v0.1.0`, `v0.1.1`, `v0.1.2`). The Marketplace is not part of this decision.

**Why.** A public Packagist package needs a declared license, and a host site requires the add-on by Composer name rather than by path. Matching the sibling add-ons keeps one license across them, and the file can change if UAMS legal decides otherwise.

**Rejected.** Waiting for UAMS legal before declaring a license: the package is already listed and cannot be used publicly without one. Requiring the add-on from a path repository: it ties a site to one machine's checkout.

**Companion.** `UAMS-Web/aether-listings-management#39`, `UAMS-Web/uams-statamic#261`.

## 2026-11-12: `aether-people` is suggested, and the add-on is Business Profile only (UAMS-Web/uams-statamic#418)

**Decision.** `composer.json` suggests `uams-web/aether-people` and does not require it: the add-on reads provider and location entries through collection handles set in its config, and calls no `aether-people` class. The add-on syncs to Google Business Profile only and defines no destination interface for other listing directories.

**Why.** The sync needs entries, not the package that defines them. Reading through configured handles keeps the add-on installable while the people collection still lives in the site (`UAMS-Web/uams-statamic#281` moves it), lets the two add-ons release on their own schedules, and keeps every handle unchanged. One destination exists, so an interface drawn from it would only describe Business Profile; Doximity and MyChart feeds are out of scope for the epic.

**Rejected.** Requiring `aether-people`: it would install the whole people layer for a sync that only reads entries, tie each release of this add-on to one of that add-on, and fail on a site whose people collection has not moved yet. A destination interface now: an abstraction with one implementation fixes its shape before a second destination shows what the shape must be; it can be extracted when a ticket adds one.

**Companion.** `UAMS-Web/uams-statamic#419`, `UAMS-Web/uams-statamic#418`.

## 2026-12-09: Review access is scoped through a public entry-scope interface that fails closed (UAMS-Web/aether-listings-management#144)

**Decision.** The add-on defines a small public interface for "which entries may this user act on" (the entry ids a user may act on, or unscoped, and a single-entry check), documented and versioned, and the host binds it. With no implementation bound, a user who is not a super user sees no reviews; a configuration key turns scoping off explicitly for a site with no organization model. Statamic permissions still gate every action, and the scope narrows which reviews they apply to.

**Why.** The review features need the answer that `aether-people`'s editing scope already computes, and the 2026-11-12 decision keeps this add-on from calling `aether-people` classes. The interface follows the add-on's own seams (`Transport`, `CreateQuotaStore`): the host supplies the answer and tests use an in-memory one. Review text can describe care, so a missing binding hides reviews rather than showing them, and the opt-out makes exposure a deliberate choice.

**Rejected.** Reading the user group's `organizations` field in this add-on: it copies the organization-tree walk and the exemptions that `aether-people` owns, and drifts from them. Keeping the interface internal: the host has to implement it, so the contract must be documented. Failing open: any misconfiguration would show every permission holder every review. Failing closed with no opt-out: a site without an organization model could not use the review screens.

**Companion.** `UAMS-Web/aether-listings-management#144`, `UAMS-Web/aether-listings-management#158`, `UAMS-Web/aether-clinical#125`.

## 2026-12-09: The add-on registers its review and performance features behind switches (UAMS-Web/aether-listings-management#164)

**Decision.** The add-on registers its Artisan commands, scheduled tasks and Control Panel pages for the review and performance features, and only when the feature's configuration switch is on; with the switches off it registers nothing and stays the library it is today. Pub/Sub intake is a scheduled pull command rather than a public route, subject to confirming that pull works through the existing `Transport`.

**Why.** A site adopting the features should not have to wire every command, schedule entry and page by hand, and the add-on already ships the Control Panel build. A switch per feature keeps a sync-only site unaffected. A pull command avoids a new public endpoint and the token verification it would need.

**Rejected.** Classes only, host wires: it pushes every command, schedule entry and page mount onto each site. Mixed (pages registered, jobs host-dispatched): two wiring models in one add-on for no gain in control.

**Companion.** `UAMS-Web/aether-listings-management#164`.

## 2026-12-09: Clinical collection scoping is a registry in aether-people (UAMS-Web/aether-clinical#125)

**Decision.** The `people` editing scope in `UAMS-Web/aether-people` is generalized into a registry: a collection registers its handle and the fields that link an entry to an organization, and one entry policy binding, one listing hook and one save listener serve every registered collection. `aether-clinical` registers `clinical_locations` and `clinical_resources` first; its reference collections stay unscoped until one is shown to have an owner.

**Why.** `aether-clinical` always requires `aether-people`, so no new package is needed to share the logic, and Statamic binds a single class over `EntryPolicy`, which `aether-people` already holds.

**Rejected.** Implementing the scope in `aether-clinical`: it duplicates the organization resolution and clashes on the policy binding. A new shared package: an extra release for a dependency that already exists.

**Companion.** `UAMS-Web/aether-clinical#125`, `UAMS-Web/aether-listings-management#166`.

## 2026-12-09: Review and metric data is stored and used inside the application (UAMS-Web/aether-listings-management#169)

**Decision.** The epic's storage design stands: reviews, review snapshots and daily metrics are stored and used inside the application, and totals and period comparisons over UAMS's own listings are allowed. Google's Business Profile API policy restricts use of API content outside the application, and bars combining data across businesses. Retention is configurable and a purge job ships with the storage.

**Why.** The policy bars storing API content "for use outside of your Business Profile project", and the project is the approved Cloud project behind UAMS's own application and its own listings. The dashboards and exports serve UAMS's own listings inside that application.

**Rejected.** Live fetch with a cache of at most 30 days: it loses the edit history and trend analysis the epic exists to provide.

**Companion.** `UAMS-Web/aether-listings-management#145`, `UAMS-Web/aether-listings-management#144`.

## 2026-12-09: Reviews and daily metrics are stored in add-on tables behind interfaces (UAMS-Web/aether-listings-management#144)

**Decision.** The add-on ships Eloquent models and migrations for reviews, review snapshots and daily metrics, loaded only when the review features are switched on, behind interfaces with an in-memory implementation for tests. Hosts can rebind the interfaces. Reviews and snapshots share a table; daily metrics sit in their own table keyed by location, metric and date.

**Why.** Measured on production: about 15,100 reviews across all silos, and about 5.0 to 9.1 million metric rows a year at 2,278 listings and 6 to 11 metrics. Indexed tables with pruning handle that volume, and the interfaces keep the implementation replaceable.

**Rejected.** Host-bound interfaces only: every site builds the same schema. Statamic entries: a poor fit for the metric volume and for edit snapshots.

**Companion.** `UAMS-Web/aether-listings-management#145`.

## 2026-12-09: Reviewer data is stored as Google returns it and deleted when Google stops returning the review (UAMS-Web/aether-listings-management#167)

**Decision.** The add-on stores everything Google returns for a review: the reviewer's display name and profile photo (as a URL only, never image bytes), the rating, text and times, and the reply with its state. Anonymous reviewers are stored without a name, as Google returns them. When a review stops appearing in Google's list, the daily sweep deletes the stored review and its reviewer fields.

**Why.** Reviewer names, photos and text are public on Google Maps, so storing them adds no exposure, and the reply workflow works best with the full context. Deleting a review when Google stops returning it keeps the stored copy from outliving the public one.

**Rejected.** Name only without the photo, and no reviewer identity: both give the reply workflow less context for no gain in privacy beyond what Maps already shows.

**Companion.** `UAMS-Web/aether-listings-management#145`, `UAMS-Web/aether-listings-management#151`.

## 2026-12-09: Review permissions are six nested actions plus two for performance, with no default grants (UAMS-Web/aether-listings-management#165)

**Decision.** The add-on registers `view reviews` with six nested permissions (`create review replies`, `approve review replies`, `send review replies`, `acknowledge reviews`, `flag reviews as needing a reply`, `manage review reply templates`) and two separate performance permissions (`view performance metrics`, `export performance metrics`). A direct reply with approval off needs both `create` and `send`. A review with no reply counts as needing one, and a person can also flag or clear it, where a clear records that no reply is needed. Acknowledged is a separate state meaning a person has looked at the review; setting or clearing the flag, or sending a reply, also acknowledges, and acknowledging alone leaves the flag untouched. No permission is granted to a shipped role on install.

**Why.** Permissions say what a role may do and the approval switch says which steps a reply must pass, so keeping them apart means roles do not change when the switch does. An export is a bulk action with a different audience, and shared reply wording sits with a smaller group.

**Rejected.** `send` alone as the direct-reply permission, one combined performance permission, managing templates under an existing permission, a manual-only or derived-only needs-reply flag, and default grants on install.

**Companion.** `UAMS-Web/aether-listings-management#158`.

## 2026-12-09: A review is visible when either of its entries is in the user's scope (UAMS-Web/aether-listings-management#166)

**Decision.** A provider listing's review is visible when either its `people` entry or its `clinical_locations` entry is in the user's scope. A user in several groups sees the union of their groups' organizations. A review whose entries are in no organization is visible only to unscoped users (super users and holders of `configure collections`), and the daily sweep reports the count of those reviews. Visibility follows an entry's current organization, and an unpublished entry keeps its last organization.

**Why.** Both sides answer to a review: a clinic for its location and a provider's group for the person. The review is already public, and requiring both entries would leave most provider reviews with nobody able to answer.

**Rejected.** Both entries in scope, per-group visibility, a fallback group for reviews with no organization, and the organization at the time of the review (a moved clinic's reviews would stay with an owner who no longer manages it).

**Companion.** `UAMS-Web/aether-listings-management#158`.

## 2026-12-09: Reply approval is one global switch, never self-approved, with a shared queue and indefinite audit rows (UAMS-Web/aether-listings-management#151)

**Decision.** The approval workflow has one global switch for the whole add-on. A reply can be approved by anyone holding `approve review replies` whose scope covers the review, never by its drafter, even with both permissions and including super users. Replies awaiting approval sit in a shared queue within the user's scope, and a person can assign one to an approver. Audit rows record who drafted, edited, approved, rejected and sent a reply, with a time and the reply text as approved. They are kept indefinitely by default, an operator can set a retention window, and deleting a stored review when Google stops returning it does not delete them.

**Why.** The permission model already controls who can send, so a per-group switch would add a settings screen and a lookup on every reply for a need nobody has stated. A second person is the point of the workflow, so a drafter cannot approve their own reply. The audit rows are the record of what UAMS Health said, so they outlive the review.

**Rejected.** A per-group or per-role switch, self-approval, a named approver list, owner assignment, routing by rating threshold (owner and threshold routing can be added later), deleting audit rows with the review, and a fixed purge window.

**Companion.** `UAMS-Web/aether-listings-management#160`, `UAMS-Web/aether-listings-management#161`, `UAMS-Web/aether-listings-management#163`.

## 2026-12-09: The reply guardrail is a required checklist acknowledged before every send (UAMS-Web/aether-listings-management#173)

**Decision.** The reply form carries a visible warning and a short required checklist that a reply must not confirm the reviewer is or was a patient or disclose health information, acknowledged before every send. It applies to every send including a templated reply, when a template is saved, and at the approval step, where the approver sees the recorded acknowledgement. The acknowledgement is recorded in the audit trail. There is no keyword check. The wording lives in the add-on's language file, owned by compliance.

**Why.** A harmful reply needs no special words and a harmless one can contain them, so a keyword check cannot recognize the actual harm. A recorded acknowledgement shows the writer engaged with the rule.

**Rejected.** Advisory text only, a keyword check that blocks, and a non-blocking keyword warning.

**Companion.** `UAMS-Web/aether-listings-management#150`, `UAMS-Web/aether-listings-management#162`.

## 2026-12-09: Performance numbers are sums of listing values, labeled, with a listing-type filter (UAMS-Web/aether-listings-management#174)

**Decision.** Every performance number is the sum of listing-level values, and each listing is counted once in each summary. A provider's number is the sum of their listings, a clinic's is its location listing plus the provider listings at that location, and the system-wide total is every listing in scope. A listing-type filter (location listings, provider listings or both) applies to every summary. Impressions are labeled as listing impressions, and the page states that a person who sees two listings counts twice.

**Why.** The six event metrics sum exactly, and only the unique-user impressions overcount across listings. A listing belongs to one location and one provider, so each summary partitions the listings and the clinic numbers add up to the system total.

**Rejected.** Side by side with no totals, one primary listing, a clinic number from the location listing alone, and a system total from location listings only.

**Companion.** `UAMS-Web/aether-listings-management#153`.

## 2026-12-09: A listing is counted in each of its service lines (UAMS-Web/aether-listings-management#175)

**Decision.** A provider listing takes its service line from the person's `service_line`, and a location listing from the location's `service_line` values. A listing with several service lines is counted in each, so service line groups can overlap and do not sum to the system-wide total, and the page says so. A "None." entry is its own group, and a listing with no value shows under "No service line" and stays in every total. The handles are read from `config/aether-listings-management.php`.

**Why.** A provider has one service line and a location can have several, so overlap arises only for location listings. Counting in each keeps real numbers, where a primary or an even split would invent them.

**Rejected.** A provider listing taking the location's service line, one primary service line, an even split, and leaving listings with no value out of service line views.

**Companion.** `UAMS-Web/aether-listings-management#153`.

## 2026-12-09: Two Find-a-Doc changes have no counterpart in the add-on (UAMS-Web/aether-listings-management#143)

**Decision.** The held-create count in the sync summary (`UAMS-Web/UAMSWP-Find-a-Doc#1550`) and the post name on failures that carry no store code (`UAMS-Web/UAMSWP-Find-a-Doc#1583`) are not ported. The other nine changes in the v2.7.0 to v2.9.1 table are ported.

**Why.** The add-on has no run summary and no per-post run. `Sync::run()` returns one `Outcome` per item, and a held create is already its own action, `deferred`, so a host counts it apart without help. Every failure `Sync` reports belongs to an item with a store code, and the outcome names it. The summary and the post-level log entry are WordPress concerns that a host builds on the outcomes.

**Rejected.** Adding a held count or a post title to `Outcome`, which would carry a WordPress concept the add-on has no use for.

**Companion.** `UAMS-Web/aether-listings-management#177`, `UAMS-Web/aether-listings-management#178`, `UAMS-Web/aether-listings-management#179`.

## 2026-12-10: Google data is kept 30 days by default, counted from when a copy was first stored (UAMS-Web/aether-listings-management#182)

**Decision.** Two add-on settings limit how long data fetched from the Business Profile APIs is stored: a toggle, on by default, and a day count, 30 by default with no upper limit. The days count from when a copy was first stored, and fetching it again does not restart the count. A copy is one version of a review (told apart by its update time) or one metric value for a location, metric and day. A reply, a changed reviewer name or photo, or a revised value updates the copy and keeps its date. A purged copy is not stored again while the limit is on; a one-way hash recognizes it. Audit rows are the add-on's own records and are not covered. Expiry continues after a feature is switched off, both included: the purge command and its hourly schedule are registered whatever the switches say, an exception to `UAMS-Web/aether-listings-management#164`, and the schedule is skipped where no storage table exists. Changing the limit takes a site-wide administrator permission, read as Statamic's standard add-on settings check: a super user, `configure addons` or the add-on's `edit settings` permission. Rejected: super users and `configure addons` only, and super users only, each needing custom enforcement on the page and the save. This replaces the default recorded for `UAMS-Web/aether-listings-management#169`, where nothing was purged unless a window was set; the rest of that decision stands.

**Why.** The policy page says stored content must be stored temporarily for no more than 30 calendar days. Counting from first storage keeps every copy inside the window, and updating a copy without moving its date means no field outlives it.

**Rejected.** Counting from the last fetch, which keeps a refreshed copy indefinitely. Counting from the data's own date, which never stores a review older than the window. Capping the day count at 30.

**Companion.** `UAMS-Web/aether-listings-management#145`, `UAMS-Web/aether-listings-management#182`.

## 2026-12-10: The lowest-version compatibility resolve does not block on security advisories (UAMS-Web/aether-listings-management#193)

**Decision.** The `composer update statamic/cms --prefer-lowest` step of the compatibility job runs with `--no-security-blocking`. Every other install and advisory check is unchanged, and nothing the add-on ships changes. The same applies to `UAMS-Web/statamic-addon-template` and the add-ons that carry the step.

**Why.** The job tests the oldest versions the add-on allows, in a throwaway runner, and old versions keep collecting advisories. Two `laravel/framework` advisory ranges also match every release, so the step could not resolve at all.

**Rejected.** Ignoring those two advisory IDs, which breaks again on the next such advisory and leaves entries to remove. Waiting for the ranges to be corrected, which blocks every pull request with no known date.

## 2026-12-11: Listing sync Control Panel state is kept in files under storage

**Decision.** The modes saved in the Control Panel and the sync's activity log are JSON files under `storage/statamic/listings-management`, behind the `ModeStore` and `ActivityLog` interfaces so a host can keep them elsewhere. Silos stay defined in configuration and are shown read-only. The pages and their permission are registered only with `sync.enabled` on. [`UAMS-Web/aether-listings-management#215`](https://github.com/UAMS-Web/aether-listings-management/issues/215).

**Why.** A sync-only site may have no database, clearing the cache would put a silo back to its configured mode, and Statamic's add-on settings page replaces every saved setting when it is saved.

**Rejected.** The cache, which a deploy may clear. A database table, which only the review and performance switches load. The add-on's Statamic settings, which another settings save would drop the modes from. Editing silo definitions in the Control Panel: the site keeps account groups in configuration.

## 2026-12-11: A listing no published entry stands behind is reported, then closed after 14 days, and never deleted (UAMS-Web/aether-listings-management#218, UAMS-Web/aether-listings-management#239)

**Decision.** The add-on records, per listing, where its store code came from (the location entry, the provider entry and the slugs it was built from), and per orphan when its entry was first found unpublished, deleted, or no longer placed at that location. The records are JSON files under `storage/statamic/listings-management`, behind the `OrphanRecords` interface, kept for the same reason as the modes and the activity log. A daily command, `statamic:listings-management:orphans`, reads Google's inventory, reports each orphan with its cause and the days left, and closes a listing after 14 continuous days: `openInfo.status` set to `CLOSED_PERMANENTLY`, and the website, description, phone numbers, labels, additional categories and URL attributes cleared. Only a silo in live mode writes; a dry run logs the planned closure and writes nothing, and an entry set to draft and published again within the period leaves no trace. A slug change is reported and never closed, since a person must rename the listing's store code. A closed listing is kept and never released or deleted: the add-on has no call that deletes a listing (`UAMS-Web/aether-listings-management#239`). A closed listing whose entry is published again stays in the report for a person to reopen; reopening is not automatic.

**Why.** A provider or location unpublished or removed by mistake should not lose its listing, so closing waits 14 days and is reported before and after. Closing is reversible by a person in Google, and deleting is not. A delete measured on `UAMSWP-Find-a-Doc#990` did not free the store code, so a deleted listing's code could not be reused and a closure keeps the same outcome with the history intact. The earlier lean to delete provider listings is withdrawn.

**Rejected.** Deleting a listing, for the reasons above. A database table for the records, which a sync-only site may not have. Closing at the first unpublish, which acts on an edit in progress. Matching a listing by a stored Google location ID rather than its store code, which would change how every listing is found. Releasing a closed listing, which belongs to a later decision.

**Companion.** `UAMS-Web/UAMSWP-Find-a-Doc#930`, `UAMS-Web/UAMSWP-Find-a-Doc#992`.

## 2026-12-12: An approval covers one reply to one wording of a review (UAMS-Web/aether-listings-management#160)

**Decision.** With the approval switch on, nobody approves a reply after writing any part of it, not only the last edit. The writers of a posted reply stay writers of an edit made while it is still on the review. An approval, and a send, are refused where the review's rating or text, or the reply it carries, has changed since the reply was written. An unsent reply is deleted with its review. The send is held to the approved text inside the reply service, so a queued retry and any other caller meet the same check. Deleting a sent reply is unchanged by the switch.

**Why.** A second person is the point of the workflow (#151), and a reply approved for one review text can be wrong for another.

**Rejected.** Excluding only the last writer from approval, and keeping an approval across an edited review.

**Companion.** `UAMS-Web/aether-listings-management#151`, `UAMS-Web/aether-listings-management#161`.

## 2026-12-14: A deleted review closes its reply work with a recorded reason, and its history is read by the entries recorded on it (UAMS-Web/aether-listings-management#188)

**Decision.** When a review's last stored version expires, or Google says the review is gone, its unsent reply and its assignments are deleted and the reply history gains a step saying which of the two happened (`expired` or `removed`). A queued retry asked for before then is not sent, even where the review is stored again by the time it runs, and its history step carries the same reason; a change asked for after the review came back is sent as usual. The reason takes the place of the retry's request number in the cache, now kept by location and review id, so losing the entry stops the retry rather than letting it through; a retry waiting across the upgrade is not sent. Each history row names the location and provider entries its review belonged to, and the Control Panel lists the history of deleted reviews to users whose current scope covers the entries on the review's latest row. Rows recorded before the entries were kept, for a review already gone, name none, and only users no scope limits see them.

**Why.** The history is the only record left once the review goes (#161), so it has to say why work stopped and stay readable by the right people. Deciding access by the entries recorded on the row needs no call to Google and no copy of the review, and applies the scope the user has today.

**Rejected.** Keeping the review, or a reduced copy of it, to show the history against, which the retention limit (#182) forbids. Asking Google which entry a deleted review's location belongs to on every page load. Showing history with no recorded entries to every reader of reviews.

**Companion.** `UAMS-Web/aether-listings-management#188`.

## 2026-12-14: The Pest job runs a Windows leg, and no macOS leg (UAMS-Web/aether-listings-management#293)

**Decision.** `ci.yml` passes `windows-jobs: pest` beside `linux-only: true`, so the Pest suite runs on Ubuntu and Windows and every other job on Ubuntu alone.

**Why.** Windows and macOS are both supported development platforms, and a Windows-only failure has happened (a shared license-check cache lock, #126) that no Ubuntu run could show. Runner time on a public repository is not billed.

**Rejected.** Linux only, which leaves a known class of failure to development machines. All three systems: no macOS-only failure is recorded.

**Companion.** `UAMS-Web/aether-listings-management#294`.

## 2026-12-14: The `statamic/cms` floor is `^6.43.2` (UAMS-Web/aether-listings-management#295)

**Decision.** `composer.json` requires `statamic/cms` `^6.43.2`. The operator decided that every repository raises its floor to this release.

**Why.** The versions in use are on the 6.43 line or later, so the older releases the constraint allowed were not being tested.

**Rejected.** Keeping `^6.35`, which promises releases nothing runs.

**Companion.** `UAMS-Web/aether-listings-management#295`.

## 2026-12-15: A reply missing from two import runs is deleted, with a history row (UAMS-Web/aether-listings-management#311)

**Decision.** A list read that has no reply for a review whose stored copy has one clears the stored reply and adds a `deleted` history row with no user, under two guards. The missing reply must be confirmed by a read in a later import run than the first miss. And the reply's newest history row must be older than the add-on's own send wait window. The sweep does not settle, so only an import confirms a deletion. The window is set from a measurement of how long Google's list lags behind a send, taken during the build (#314).

**Why.** A reply deleted in Google's own tools otherwise stays shown as live, and its history ends at "Sent to Google".

**Rejected.** Leaving the stored reply in place, which keeps that gap. Keeping the reply and only marking it not found on Google, which is reversible but leaves the history gap and gives half an answer.

**Companion.** `UAMS-Web/aether-listings-management#314`.

## 2026-12-15: Record reply changes made on Google, with no user (UAMS-Web/aether-listings-management#267)

**Decision.** When the sweep or the import stores a review whose current reply then differs from the one held, the reply history gains a row with no user: `changed` for a reply edited or written in Google's own tools, and `rejected` for a reply Google rejected after taking it. A review stored for the first time adds no row. The read takes the per-review lock the add-on's sends take, so it never lands inside a send, and a read that cannot get it within the send's own wait stores the review without a row. Text the history's newest row already shows live on Google (sent, changed or rejected) adds no `changed` row, and a rejection that row already records adds no `rejected` row, so the add-on's own sends are not recorded twice. The comparison is made on what the store holds before and after the read, so the rules on which read wins are unchanged: a rejection of the same reply version is recorded when the import's second read applies it.

**Why.** The history ended at "Sent to Google" for a reply that was no longer live, and the reviews page showed a state the history did not explain.

**Rejected.** Recording inside `ReviewStore::save()`, which the add-on's own read-back also calls, so every send would need a way to say it was not a change from Google. Recording a rejection on a single read that disagrees with the held state, which the store treats as unsettled. Recording a reply deleted in Google's own tools, which no read can detect while a read with no reply leaves the stored one. Matching the newest row's text whatever its step, which missed a reply pasted on Google after an unsent or unconfirmed one with the same text.

**Companion.** `UAMS-Web/aether-listings-management#267`.

## 2026-12-15: The send window for a reply missing from Google is one hour, unmeasured (UAMS-Web/aether-listings-management#314)

**Decision.** `ReplyChanges::SEND_WINDOW_SECONDS` is 3600. A reply missing from an import's list read is cleared only when a read in a later import run also misses it and the reply's newest history row is older than this window. The window is a cautious value chosen without a measurement: no live send was made to measure how long Google's list lags behind one, and a send to a real listing needs the operator's approval.

**Why.** Keeping a reply that is already gone costs a later import run one more pass, while clearing one that is still live loses the stored copy of a public reply. With the lag unmeasured, the window errs toward keeping.

**Rejected.** A window of the add-on's own send wait (15 seconds), which is the wait for a lock, not a bound on Google's lag. Measuring first with a live send, which was not approved.

**Residual.** The real lag is unmeasured. A measurement can only shorten the window, and #317 holds it.

**Companion.** `UAMS-Web/aether-listings-management#314`, after the decision of `UAMS-Web/aether-listings-management#311`.

## 2026-12-27: A mobile unit's providers are left out of the Google listings automatically (UAMS-Web/aether-listings-management#362)

**Decision.** A provider at a location that carries the `mobile-unit` term is excluded from the Google listings sync, whatever the `exclude_providers` toggle says. The mobile unit's own listing and `exclude_providers` for every other location are unchanged.

**Why.** A provider listing carrying a vehicle's street address is the case the service-area work set out to prevent, and a mobile unit is the only location type with no fixed address to send. Option A relied on an editor switching each provider off.

**Rejected.** Keeping the toggles as the only rule (option A). Excluding the providers of any excluded location (option C), which overrides `exclude_providers` silently for every other excluded location.

**Residual.** Whether these providers should get a service-area listing of their own is not decided.

**Companion.** `UAMS-Web/aether-listings-management#363`.
