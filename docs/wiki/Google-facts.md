What was confirmed about Google's Business Profile APIs while the review and performance features were built, with where each fact came from and when. An entry is here only because it was read from Google's reference or seen in a live response. The facts the add-on's code relies on are in this list; anything not confirmed is listed at the end as unconfirmed, with no value given.

A reference read says what Google documents on that day. A live read says what one call returned for one listing, and a single listing cannot tell Google's rule from that listing's own history. Google changes these APIs, so a fact here is as of its date.

## Hosts and scope

| Fact | Source |
| --- | --- |
| Reviews are served by the v4 host, `https://mybusiness.googleapis.com/v4`, which stays available: Google's migration page says no deprecation of its methods is announced. | Reviews guide and migration page, read 2026-12-10. A live `reviews.list` call returned `totalReviewCount` from this host. |
| Notification settings are served by `https://mybusinessnotifications.googleapis.com/v1`. | Google's reference, read 2026-12-10. |
| Daily metrics are served by `https://businessprofileperformance.googleapis.com/v1`. | Google's Performance API reference, read 2026-12-10. |
| One scope, `https://www.googleapis.com/auth/business.manage`, is accepted by every method the add-on calls. | Google's reference, read 2026-12-10. |
| A second reviews API exists, the Business Profile Reviews API at version `v1alpha`. It names a review `locations/{location}/reviews/{review}`, returns a star rating as an integer where v4 returns `ONE` to `FIVE`, and replaces a reply with `PATCH` where v4 uses `PUT`. The add-on does not use it. | Reviews API reference, read 2026-12-10. |

## Quotas granted

Read from the Google Cloud console on 2026-12-10, in the Quotas and System Limits tab of each API, for the project the sync's credentials belong to. Every row was at no use and adjustable. A quota of 0 would mean the project was never granted access to that API.

| API | Quota |
| --- | --- |
| v4 | Requests per minute 600; V4 General requests per minute 3,000; Requests per day 250,000; Update requests per minute 300 and per day 10,000; Create requests per minute 60 and per day 100; Insights requests per minute 600 |
| Notifications | Requests per minute 300 |
| Performance | Requests per minute 300 |
| Reviews `v1alpha` | Requests per minute 300 |

The console shows no row for reviews on the v4 host. The add-on paces review and metric reads at 300 a minute for each API, which is inside every per-minute row above. The daily create limit the sync keeps to is a separate rule, in [Living with the daily create limit](Living-with-the-daily-create-limit.md).

## Reviews

| Fact | Source |
| --- | --- |
| `reviews.list` returns at most 50 reviews a page, takes a `pageToken` and an `orderBy`, and returns `totalReviewCount`. | Reference, read 2026-12-10; the count was seen in a live response. |
| `list` and `updateReply` are documented as valid only for a verified location. | Reference, read 2026-12-10. |

## Performance metrics

| Fact | Source |
| --- | --- |
| The daily metrics are `BUSINESS_IMPRESSIONS_DESKTOP_MAPS`, `BUSINESS_IMPRESSIONS_DESKTOP_SEARCH`, `BUSINESS_IMPRESSIONS_MOBILE_MAPS`, `BUSINESS_IMPRESSIONS_MOBILE_SEARCH`, `BUSINESS_DIRECTION_REQUESTS`, `CALL_CLICKS`, `WEBSITE_CLICKS`, `MESSAGING_CLICKS`, `BUSINESS_BOOKINGS` and `BUSINESS_FOOD_MENU_CLICKS`. `BUSINESS_CONVERSATIONS` and `BUSINESS_FOOD_ORDERS` are marked deprecated. Only daily data exists. | Reference, read 2026-12-10. |
| A day's `value` is absent when it is zero. | Reference, read 2026-12-10, and seen live: the response held a dated entry for every requested day, empty days included. |
| All eleven metric names sent in one live call were accepted, the two deprecated ones included. Four returned no data for that listing: `BUSINESS_CONVERSATIONS`, `BUSINESS_BOOKINGS`, `BUSINESS_FOOD_ORDERS` and `BUSINESS_FOOD_MENU_CLICKS`. | One read-only call on 2026-12-09 for one listing, over 2022-01-01 to 2026-12-10. |
| Google returned about 18 months of days: the earliest day with a value was 2025-06-07. | The same call. One listing, so this does not separate Google's window from the listing's age. |
| The latest day with a value was 2026-12-07 for a call made on 2026-12-09, a delay of about 3 to 6 days. | The same call. It does not establish a finalization schedule. |
| A search keyword carries either a `value` or a `threshold`, which means the real value is below it. | Reference, read 2026-12-10. The add-on does not store keywords. |

## Notifications

| Fact | Source |
| --- | --- |
| From December 15, 2026, Business Profile stops delivering to a topic that is not verified to belong to the project the OAuth client is in. | Google's [notification setup page](https://developers.google.com/my-business/content/notification-setup). |

## Not confirmed

These have no confirmed value, and the add-on does not depend on one.

- The most `locationNames` and the largest `pageSize` that `batchGetReviews` accepts. The add-on does not call it.
- What `reviews.list` returns for a listing that is not verified. The add-on records the refusal with Google's message.
- How Google sends a day it has not processed yet.
- The metrics' time zone and any maximum range per call.
- The shape of a review notification. It is recorded here once a real one has been captured, which [#264](https://github.com/UAMS-Web/aether-listings-management/issues/264) waits for.
