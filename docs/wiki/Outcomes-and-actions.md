A run decides one action for each item it is given, in the order it is given, and returns one outcome per item. The add-on records outcomes from queued and manual runs. The [Control Panel activity log](Configuration.md#control-panel) leaves out listings that already match. This page lists the actions, how a decision is made, and what an outcome carries.

## How an item is decided

The sync looks at an item in this order and stops at the first that applies:

1. The content excludes it: `skip`, reason `Excluded from Google Business Profile by the content`. An excluded item is never looked up, so an existing listing is left alone.
2. The item's brand has no silo: `skip`, reason `No silo for this location's brand`.
3. The silo is off: `skip`, reason `Silo <name> is off`.
4. The silo has no account group for the item's kind: `skip`, reason `Silo <name> has no <kind> account group`.
5. The store code is longer than 64 characters (counted as UTF-8 characters): `review`. Nothing is sent. Since v0.4.0.
6. The store code is looked up among every listing the credentials can see:
   - No listing has it: the item is a create (see below).
   - It is on two or more listings: `review`, reason `Store code is on <n> listings`.
   - It is on one listing in another account group than the silo keeps that kind in: `review`. The reason says whether the group is the silo's other group, another silo's group, or a group no silo owns (`parked`).
   - It is on one listing in the right group: the item is an update.

The sync writes only into the account group its silo keeps that kind in. It never deletes anything (a listing no published entry stands behind is closed after 14 days, see [Orphaned listings](#orphaned-listings)), never creates a listing whose store code exists anywhere, and never replaces or removes a photo.

## Actions

| Action | Meaning | Settled |
| --- | --- | --- |
| `skip` | Nothing is done: the item is excluded, has no silo, its silo is off or lacks the group, or a create lacks a required field. | Yes |
| `noop` | The listing already matches the content. | Yes |
| `update` | The listing's fields, attributes or photos differ and are written (or in a dry run would be). | Once written |
| `create` | No listing has the store code, so one is created (or in a dry run would be). | Once written |
| `review` | A person has to look: the store code is too long, is on two listings, or is on a listing in a group this item may not write. | No |
| `error` | A call to Google failed. | No |
| `deferred` | A create waits because Google refused one for the day or the daily budget is spent. Since v0.4.0. | No |
| `close` | An orphaned listing is closed on Google after 14 days with no published entry behind it, or in a dry run would be. | Once written |

An outcome is settled when it is final for the content it was decided from. A review depends on Google's state, an error may clear, a dry run wrote nothing, and a deferred create goes again once its resume time comes, so the next save of the entry runs it again.

## Orphaned listings

A listing is an orphan when no published entry stands behind it: the entry is unpublished or deleted, or a provider is no longer placed at that location. The Listing sync log page lists every orphan with its cause, when it was first found, and the days left. `php please statamic:listings-management:orphans` does the same on the command line, and `--report` stops there; without it, a listing whose entry stayed unpublished for 14 continuous days is closed on Google. The command is scheduled daily when the sync is on.

- **A closure** sets the listing to permanently closed and clears its website, description, phone numbers, labels, additional categories and URL attributes. It is logged with the action `close`. A silo in dry run logs the planned closure and writes nothing.
- **An entry published again** before the 14 days leaves nothing to close and clears the record. A listing already closed stays closed and in the report, for a person to reopen in Google.
- **A slug change** (the entry or its parent was renamed, so the listing's store code no longer matches) is reported and never closed.

## Updates

An update compares only the fields the sync owns: `title`, `storefrontAddress`, `serviceArea`, `phoneNumbers`, `websiteUri`, `categories`, `profile`, `regularHours` and `specialHours`. A field the content does not state is never compared, so the sync cannot clear it. The pin (`latlng`) is sent on a create and never on an update: Google refuses a pin update on a listing whose pin it manages, and one refused field fails the whole patch. Photos, posts and questions belong to people and are never touched, except that missing photos are added.

Values are compared after normalization, so a formatting difference is not a change:

- Phone numbers compare by digits, without the United States country code (`+15016868149` and `(501) 686-8149` are the same).
- Titles and descriptions compare with every run of white space (a non-breaking space, a double space, a tab) reduced to one space, because Google stores them that way.
- Categories compare by resource name, the additional ones in any order.
- Hours compare as periods in any order, and special hours only from today on.

Business Profile attributes are read from Google only when the content states some, so a provider item costs no extra call. Only true or false attributes are compared. An attribute the content gives no answer for is left out, so an attribute is never turned off for want of an answer.

Which attributes exist depends on the listing's primary category, and Google fails a whole attribute update that names one the listing does not take. So before writing, the sync reads the true or false attributes Google accepts for that listing (deprecated ones left out) and writes only those. The names it leaves out are listed in `attributes_skipped` on the outcome, and the rest still go. The accepted list is read only when there is an attribute to write, on a create as on an update.

When a write replaces special hours already on the listing for dates the content does not state, the reason ends with `; replaces the listing's special hours on <dates>`, so hours kept by hand are seen before they go.

A photo goes only when its address has not been sent to that listing before. An unchanged image makes no call, and a changed image, being a new address, is sent. See [Photos](Photos.md).

## Service-area listings

A location with the `mobile-unit` type term and the variable-hours toggle on is a service-area listing, for a business that does not serve customers at its address. It sends its stored places and no address:

- `serviceArea` has `businessType` `CUSTOMER_LOCATION_ONLY`, `regionCode` `US` and one place per stored row, each with its `placeName` (the row's `name`) and its `placeId` (the row's `place_id`). The places are compared by name and ID, in any order, so renaming a place or changing its ID is a change. The region code is not compared.
- `storefrontAddress` is not sent. A listing that still has an address gets it cleared in the same update, so `storefrontAddress` and `serviceArea` both appear in the update mask, and a new listing is created with no address.
- A mobile unit that states premises hours keeps its address and is sent as any other location, and so is a location without the term.
- The add-on holds no Google Maps or Places credential and makes no call to a Places or Geocoding API. The place IDs are stored with the places and read from the entry.

A service-area location is skipped, with the reason named in the activity log and nothing sent, when it cannot be sent whole. A list is never sent in part.

| Reason | Cause |
| --- | --- |
| `Service area listing has no stored service areas` | The `service_areas` grid is empty. |
| `Service area <name> has no place ID` | A row has a name and no `place_id`. |
| `Service area place <place ID> has no name` | A row has no name. |
| `Service area listing has <n> service areas, over the 20 Google allows` | More than 20 rows. |

An excluded location and a silo that is off are reported as before, ahead of these reasons, and a location's providers are excluded through `exclude_providers` while that toggle is on for the location, and always at a location with the `mobile-unit` term, so a provider listing never carries a vehicle's address. The sync does not look at the location's own exclusion when it decides about a provider's listing.

## Creates

A create needs `title`, `storefrontAddress` (or `serviceArea`, for a [service-area listing](#service-area-listings)) and `categories`. An item missing any of them is skipped with the reason `Cannot create, missing <fields>`. A new listing gets every photo, and its attributes are set right after it exists. If setting the attributes fails, the failure is reported with the listing already created, and the next run sets them as an update.

Creates stop at the daily budget and pause after a per-day refusal from Google. See [Living with the daily create limit](Living-with-the-daily-create-limit.md).

## Failures

A failed call is an `error` outcome whose reason is the HTTP status and Google's own message.  Where Google names causes in the error's details (an error reason, or a field and its description), they follow the message in brackets. No credential or token appears in it. Only a rate limit (HTTP 429, 500, 502, 503 or 504) is marked `retryable`. When a photo is refused, the other photos still go and the first refusal is reported with the photo's address; a rate limit ends the photo sending at once. A refused photo is not recorded as sent, so the next run sends it again.

## What an outcome carries

`Outcome::toArray()` returns plain data for a log entry:

| Key | Content |
| --- | --- |
| `store_code`, `kind`, `silo` | The item. `kind` is `provider` or `location`. |
| `mode` | The mode the silo ran in, `off` when the item never reached a silo. |
| `action`, `reason` | What was decided, and why in words for a person. |
| `fields`, `attributes` | The fields and attributes written, or that a dry run would write. |
| `attributes_skipped` | The attributes the content states that the listing does not take, left out of the write. |
| `unresolved_categories` | Category names Google has no category for. They are dropped from the listing. |
| `listing_name` | The matched or created listing's resource name, when there is one. |
| `retryable` | Whether a failure was a rate limit that a later attempt can clear. |
| `photos` | The addresses of the photos the run set out to send, or that a dry run would send. |
| `photos_sent` | The addresses Google accepted in this run, and the logo addresses counted as sent because the listing already holds a logo. The add-on keeps these addresses by listing for the next run. |
| `photos_present` | The logo addresses left unsent because the listing already holds a logo. |
| `resume_at` | For a deferred create, when it may go again, as an ISO 8601 time in Pacific time. |

The run's logger receives every outcome except the skip of an item whose silo is off, since that says nothing the settings do not.
