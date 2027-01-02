A listing's store code is the key the sync finds it by. The add-on has to produce the codes the existing listings already carry, or it creates a second listing beside each one it fails to recognize.

## How a code is made

| Listing | Store code |
| --- | --- |
| Location | Its slug. |
| Child location | `<parent slug>_<child slug>`. |
| Provider at a location | `<person slug>_<location slug>`, using the location's own slug even when it is a child. |

The rules are the WordPress sync's, so listings it keeps today are found.

## A code over the limit

Google takes a store code of at most 64 characters. A longer slug code is replaced by one built from IDs, which is then also the `{store_code}` in the listing's website address and the code in the activity log.

| Listing | Every entry in the code has a post ID | An entry has none |
| --- | --- | --- |
| Location | `id--l<location post ID>` | `id--h<32 characters>` |
| Provider at a location | `id--p<provider post ID>-l<location post ID>` | `id--h<32 characters>` |

The post ID forms are the WordPress sync's, so the listing it made is found. A post ID is read from the field `mapping.location.wordpress_source` and `mapping.provider.wordpress_source` name (`wordpress_source` by default), and counts only when it is a post on the site `mapping.wordpress_site` names (`uamshealth.com` by default). Another site's post IDs can repeat this one's, so an entry from another site gets the hashed form.

The hashed form is made from the entry IDs, so it stays the same for as long as the entries exist, however their slugs change. No slug code begins with `id--`.

Run the importer's `wordpress_source` backfill before a silo goes live. An imported entry without the field gets the hashed form, so the listing WordPress made is not found and a second one is created. A code that changes later, when the field is filled in, leaves that second listing open, and the orphan report does not show it.

A duplicated entry copies the field, so it has the same code as its original. An unpublished copy is ignored for that code. While both are published, the add-on cannot tell which the listing belongs to and syncs neither. Each of the two entries' runs reports a review outcome, `Store code <code> is claimed by <n> published entries (<entries>), so the listing is not synced`, and the reason names every claimant by collection, slug and entry ID (`clinical_locations/<slug> <id>`), with the location it is at for a provider.

To resolve it, decide which entry the listing belongs to. Clear the `wordpress_source` field on the copy, which gives it a hashed code of its own, or unpublish the copy so it is ignored for the code. The next sync then finds one claimant and updates the listing as before.

Google has not been tried with a code of either form.

## Limits

A code that is still over 64 characters, which only an entry without an ID can have, goes to review with the reason `Store code <code> is <n> characters, over the 64 Google allows`, and nothing is sent. Since v0.4.0.

## How a code is looked up

Each item's code is looked up in an index of every listing the credentials can see, across every account group. A code anywhere is found before anything is created for it. A listing with no store code cannot be matched and is left out of the index. See [Outcomes and actions](Outcomes-and-actions.md) for what each result does.

## Comparing before a silo goes live

`StoreCodeComparison::compare()` takes the codes the content generates and the codes the existing listings carry, and returns every code on one side only, generated codes first, both sorted. A code on both sides is a match and is not listed.

Each difference is an array with `store_code`, `side` (`generated` or `existing`) and `cause`:

| Cause | Meaning |
| --- | --- |
| `differs only in letter case from <code>` | The same code in another letter case. |
| `a slug is cut short against <code>` | The other side carries a slug in full where this one is cut short. |
| `no listing carries it, so the sync would create one` | A generated code with no counterpart. |
| `no content generates it, so the sync never updates that listing` | An existing code with no counterpart. |

Read the list before a silo goes live. See [Going live for a brand](Going-live-for-a-brand.md).
