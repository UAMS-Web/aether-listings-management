How reviews reach the add-on and where people read them. Replying is covered in [Review replies](Review-replies.md). Everything here needs `reviews.enabled`. A review is fetched by the import and kept current by the sweep; both are bound by the retention limit in [Data retention](Configuration.md#data-retention).

## The Listings Reviews screen

With reviews switched on, a user holding `view reviews` sees **Listings Reviews** under Listings Management in Tools in the Control Panel: the stored reviews in that user's scope, newest first, 25 to a page, with the reviewer's display name, rating, text and any reply.

- **Filters.** Location, provider, rating, reply state (none, replied, waiting for Google, rejected), acknowledgement, whether a reply is needed and the dates the review was written.
- **Acknowledging and flagging.** A user holding `acknowledge reviews` can mark a review acknowledged, and one holding `flag reviews as needing a reply` can set or clear that a reply is needed. With nothing set, a review with no reply needs one.
- **Replying.** See [Review replies](Review-replies.md#writing-a-reply).

## Importing existing reviews

With reviews switched on, `php artisan listings-management:import-reviews` reads the reviews already on every synced listing and stores them. `Notifications\ReviewListingLookup` names the location entry, and for a provider's listing the provider entry, of each Google location; the add-on binds one that matches store codes to published entries, and a site can bind its own instead. A location the lookup answers `null` for is left out and counted in the command's output. The account groups are those of the configured silos, in every mode, and the credentials are the `credentials` keys above.

The command lists the listings and queues the reading, so a queue worker has to be running. The job allows itself 300 seconds, so set the queue connection's `retry_after` higher than that. A `sync` queue reads everything inside the command, which fails with Google's message when a read cannot be made; the place is kept.

- Each listing keeps the next page to read. A run that stops, or that Google slows down, carries on from there: the job waits five minutes, or an hour when a day's quota is used up. A dropped connection or a failed sign-in is tried again after a minute, and after five such failures the job stops. Running the command again carries on an unfinished import.
- `--fresh` starts again. So does running the command once the last import has finished.
- `--report` shows each listing's counts and queues nothing: Google's total, the distinct reviews seen, those retained, those skipped because their version was purged (see [Data retention](Configuration.md#data-retention)), and those that cannot be stored because Google gives no star rating or time.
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
