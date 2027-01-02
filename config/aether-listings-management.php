<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Add-on configuration
|--------------------------------------------------------------------------
|
| Statamic merges this file into the application's config under the add-on's
| handle, so `config('aether-listings-management.silos')` reads it. The host
| publishes it to its own `config/` directory with:
|
|     php artisan vendor:publish --tag=aether-listings-management-config
|
| No credential or account group identifier belongs in this file: each comes
| from the host's environment or its published copy, and every default here
| leaves the sync doing nothing.
|
*/

return [

    /*
    | The review and performance features, each off until switched on. Switching
    | one on loads its database tables (run `php artisan migrate`), adds the
    | retention settings to the add-on's Control Panel settings and schedules the
    | hourly purge that applies them.
    */
    'reviews' => [
        'enabled' => env('BUSINESS_PROFILE_REVIEWS_ENABLED', false),
        // With this on, a reply is drafted, submitted and approved by someone else before it is sent
        'approval' => env('BUSINESS_PROFILE_REVIEWS_APPROVAL', false),
        // Where a rate-limited reply waits to be sent again; null takes the default connection and queue
        'queue' => [
            'connection' => env('BUSINESS_PROFILE_REVIEWS_QUEUE_CONNECTION'),
            'name' => env('BUSINESS_PROFILE_REVIEWS_QUEUE'),
        ],
    ],
    'performance' => [
        'enabled' => env('BUSINESS_PROFILE_PERFORMANCE_ENABLED', false),
    ],

    /*
    | The listing sync from entry events, off until switched on. With it on,
    | saving a published location or provider, or reaching its publication time,
    | queues a sync of its listings; a silo still writes nothing until it has a
    | mode. The queue needs a worker: leave a name null for the default
    | connection and queue.
    */
    'sync' => [
        'enabled' => env('BUSINESS_PROFILE_SYNC_ENABLED', false),
        // The most jobs a queue-all starts in a minute
        'per_minute' => 4,
        'queue' => [
            'connection' => env('BUSINESS_PROFILE_SYNC_QUEUE_CONNECTION'),
            'name' => env('BUSINESS_PROFILE_SYNC_QUEUE'),
        ],
    ],

    /*
    | Who sees which listings. A user sees the reviews and statistics of the
    | entries the host's `EntryScope` gives them, and with no scope bound only a
    | super user sees any. Setting `unscoped` shows every listing to everyone
    | holding the permission: for a site with no organization model, and an
    | exposure to choose deliberately.
    */
    'access' => [
        'unscoped' => env('BUSINESS_PROFILE_ACCESS_UNSCOPED', false),
    ],

    /*
    | Where the content that listings are made from is kept: the collections of
    | locations, providers and brand organizations, the field on a provider that
    | names its locations, the site a provider's listing links to, and that
    | site's address in production. A live provider listing is not written while
    | the site has any other address. `service_line_field` is the field on a
    | location and on a provider that names its service lines, which the
    | statistics dashboard groups by.
    */
    'content' => [
        'locations' => 'clinical_locations',
        'providers' => 'people',
        'organizations' => 'organizations',
        'provider_locations' => 'clinical_locations',
        'public_site' => 'health',
        'production_root' => 'https://uamshealth.com',
        'service_line_field' => 'service_line',
    ],

    /*
    | The OAuth client and refresh token the sync signs in to Google with. All
    | three come from the environment; with any one missing, nothing is synced.
    */
    'credentials' => [
        'client_id' => env('GOOGLE_BUSINESS_PROFILE_CLIENT_ID', ''),
        'client_secret' => env('GOOGLE_BUSINESS_PROFILE_CLIENT_SECRET', ''),
        'refresh_token' => env('GOOGLE_BUSINESS_PROFILE_REFRESH_TOKEN', ''),
    ],

    /*
    | The host a live silo writes from. Anywhere else, a live silo runs as a dry
    | run. Empty means no host is production, so nothing is ever written.
    */
    'production_host' => env('BUSINESS_PROFILE_PRODUCTION_HOST', ''),

    /*
    | The path of the marker file a live silo needs: a file outside the site's
    | folder whose first line is the folder the live site is in, or one above it.
    | The host above is read from the application's URL, which a copy of the site
    | can carry over; a copied environment file names the marker but does not
    | carry it, and a copy in another folder finds a marker that names this one.
    | Every server that runs the site, its queue worker or its scheduler needs the
    | file. Empty means no site is production. The Listings Sync page shows the
    | line to put in it.
    */
    'production_marker' => env('BUSINESS_PROFILE_PRODUCTION_MARKER', ''),

    /*
    | The silos: one brand's pair of Google account groups each, one for
    | provider listings and one for location listings. `brand` is the slug of
    | the brand organization a location chooses, or null for the default brand
    | (a location whose brand toggle is off). A location whose brand has no silo
    | is never synced. The account groups (`accounts/123`) are set in the host.
    |
    |     'uams' => ['brand' => null, 'accounts' => ['provider' => 'accounts/...', 'location' => 'accounts/...']],
    |
    | Two optional keys shape a silo's listing titles. `title_brand` leads a
    | provider's title (`<title_brand> - <provider> - <location>`) and defaults
    | to `UAMS Health`. `location_prefix` is what a location's title takes where
    | the location's prefix toggle is on, and defaults to `UAMS Health`; an empty
    | string means the silo never prefixes a location.
    */
    'silos' => [],

    /*
    | Each silo's mode: `off`, `dry-run` (decide and log, write nothing) or
    | `live`. A silo with no mode here is off.
    */
    'modes' => [],

    /*
    | Where the modes saved in the Control Panel and the activity log are kept.
    | Null is `storage/statamic/listings-management`. A deploy has to keep it.
    */
    'state_path' => null,

    /*
    | The most listings created in one Pacific day. Google refuses creates for
    | the rest of the day once its own limit is used (102 were accepted on
    | 2026-10-30 before the rest were refused), so this stays below it and a
    | backlog drains over several days. Updates do not count.
    */
    'create_budget' => 90,

    /*
    | How entries are read. Each value is a field handle on the entry; set one to
    | null to leave that field out. A location's address fields are the resolved
    | ones, so a child location inherits its parent's address unless it
    | overrides it.
    */
    'mapping' => [

        // The WordPress site the existing listings were made from, as `wordpress_source.site` names it.
        // Its post IDs build the store code of a listing whose slug code is over Google's limit.
        'wordpress_site' => 'uamshealth.com',

        'location' => [
            'wordpress_source' => 'wordpress_source',
            'street' => 'resolved_street_address',
            'facility' => 'resolved_facility_name',
            'facility_level' => 'resolved_facility_level',
            'suite' => 'resolved_suite',
            'city' => 'resolved_city',
            'state' => 'resolved_state',
            'postal_code' => 'resolved_postal_code',
            'map' => 'resolved_map',
            'phone' => 'phone',
            'categories' => 'google_business_profile_categories',
            'description' => ['short_desc', 'about'],
            'prefix' => 'google_business_profile_prefix_query',
            'exclude' => 'google_business_profile_exclude_query',
            'exclude_providers' => 'google_business_profile_exclude_providers_query',
            'brand_query' => 'brand_organization_query',
            'brand' => 'brand_organization',
            // The weekly hours rules, and the toggle marking hours that vary (which writes none)
            'regular_hours' => 'regular_hours',
            'hours_variable' => 'hours_variable_query',
            // The location's types, read for the mobile unit term, and the grid of the places a mobile unit serves (`name` and `place_id` per row)
            'types' => 'location_types',
            'service_areas' => 'service_areas',
            // Holiday hours and temporary changes, which the host passes already merged with the system-wide closures the location honors
            'special_hours' => 'special_hours',
            // Images, each read as its public address: the cover, the other photos, and the
            // wayfinding photo a provider's listing at the location gets
            'cover_photo' => 'featured_image',
            'other_photos' => 'gallery_image',
            'wayfinding_photo' => 'wayfinding_image',
            // A child location uses its parent's image of a kind unless both of these are on
            'photos_override' => 'image_parent_override_query',
            'cover_photo_override' => 'featured_image_parent_override_query',
            'other_photos_override' => 'gallery_image_parent_override_query',
            'wayfinding_photo_override' => 'wayfinding_image_parent_override_query',
            // Radio fields answering true, false or not applicable => Business Profile attribute
            'attributes' => [
                'google_business_profile_has_wheelchair_accessible_entrance' => 'has_wheelchair_accessible_entrance',
                'google_business_profile_has_wheelchair_accessible_restroom' => 'has_wheelchair_accessible_restroom',
                'google_business_profile_has_restroom' => 'has_restroom',
                'google_business_profile_requires_appointments' => 'requires_appointments',
            ],
            // Toggles that set an attribute true when on, and give no answer when off
            'attributes_when_on' => [
                'telemed_query' => 'has_video_visits',
            ],
        ],

        'provider' => [
            'wordpress_source' => 'wordpress_source',
            'name' => 'full_name_with_credentials',
            'short_name' => 'display_name_short_with_prefix',
            'clinical_title' => 'clinical_title',
            'categories' => 'google_business_profile_clinical_category',
            'description' => ['bio_clinical_short', 'bio_clinical'],
            'exclude' => 'google_business_profile_clinical_exclude_query',
            // The wide portrait, read as its public address, sent as the listing's cover
            'cover_photo' => 'portrait_wide',
        ],
        // The public address of the logo every listing gets; empty sends no logo
        'logo' => '',

        // The category a listing gets when its entry chooses none, by Google category ID
        'default_categories' => [
            'provider' => 'doctor',
            'location' => 'medical_clinic',
        ],

        // The query added to each listing's website; {kind} and {store_code} are filled in
        'tracking' => [
            'utm_source' => 'google',
            'utm_medium' => 'gmb',
            'utm_campaign' => 'clinical',
            'utm_term' => '{kind}',
            'utm_content' => 'profile',
            'utm_specs' => '{store_code}',
        ],

    ],

];
