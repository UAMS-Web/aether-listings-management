A listing is sent photos by address: Google fetches each one from its public address. Photos are sent from v0.3.0 on.

## What each listing gets

Photos go in this order.

| Listing | Photos |
| --- | --- |
| Location | The logo, the cover (the first address of the cover image field, `featured_image` by default), then the other photos (every address of `gallery_image`, in order). |
| Provider | The logo, the wide portrait (`portrait_wide`, first address) as the cover, and the location's wayfinding photo. The wayfinding photo is the first other photo when the provider has a wide portrait, and the cover when not. A location with no wayfinding photo leaves the provider's photos as they are. |

The logo is the address in `mapping.logo`. Empty sends no logo.

An image field is read as its public address: a string, a list of strings, or an array, or a list of arrays, carrying the address under `url`. Blank addresses are left out.

## Child locations

A child location uses its parent's image of each kind unless it overrides that kind. A child overrides a kind only when both the general toggle (`photos_override`) and that kind's toggle are on. An override with no image removes the parent's.

## Only added, never replaced

- A photo is identified by its address. The sync records an address once it is sent, so an unchanged image is never sent again, and a changed image, being a new address, is.
- A photo is only ever added. Nothing Google already holds is replaced or deleted.
- The same address under two categories is sent once, under the first.
- Google takes one logo and refuses a second with a 400 that gives no reason. Before sending a logo to an existing listing, the sync reads the categories of the listing's photos, and a `PROFILE` photo means it holds one. The logo is then not sent, its address counts as sent so the next run does not try again, and the address is listed in `photos_present`. A read that fails is not taken as an answer, so the logo is sent as before; a rate limit ends the sending as for any photo. A new listing cannot hold a logo, so its photos are not read.
- A new listing gets every photo. An existing listing gets the photos whose address was not sent to that listing before.
- The record belongs to the listing it was made for, so a different listing for the same content starts with none and is sent every photo.

## Photo history

The add-on keeps the addresses from `photos_sent` by Google listing resource name, in the `listings.json` file of the state directory, so `php artisan cache:clear` does not reach them. This includes photos accepted before a later photo fails. The runner uses the same history for queued jobs and manual runs. A history an earlier version left in the cache is taken over the first time the listing is run. Keep the state directory across deployments so the next run can skip addresses already sent.

## Failures

One refused photo does not stop the ones after it. The first refusal is reported, named by its address, as an `error` outcome. A rate limit ends the sending at once, since every later photo would be refused for the same reason, and is the failure reported so the run is retried. A refused photo is not recorded as sent, so the next run sends it again.
