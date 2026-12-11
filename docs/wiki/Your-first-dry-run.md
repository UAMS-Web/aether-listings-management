By the end of this page you will have one silo set to `dry-run` and a run that reports what it would write to Google, with nothing written.

It assumes the add-on is installed (see [Installation (README)](https://github.com/UAMS-Web/aether-listings-management#installation)) in a Statamic site that has provider and location entries, and that you have a Google OAuth client and a refresh token granted for the Business Profile scope.

The add-on includes a command for running the sync by hand. You can leave the automatic sync switched off while you test.

## 1. Publish the configuration

```bash
php artisan vendor:publish --tag=aether-listings-management-config
```

This copies `config/aether-listings-management.php` into the site. See [Configuration](Configuration.md) for every key.

## 2. Set the credentials

Add the three values to the site's environment:

```text
GOOGLE_BUSINESS_PROFILE_CLIENT_ID=...
GOOGLE_BUSINESS_PROFILE_CLIENT_SECRET=...
GOOGLE_BUSINESS_PROFILE_REFRESH_TOKEN=...
```

With any one missing, nothing is synced.

## 3. Define a silo in dry-run mode

In the published file, set one silo with its two account groups and run it as a dry run:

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

`Client::accountGroups()` lists the location-group accounts the credentials manage, as account name and display name, if you need the `accounts/...` values. Leave `production_host` empty: a dry run never writes, and an empty production host keeps every silo from writing.

## 4. Run the sync

Use the ID of one published location or provider entry.

```bash
listing_entry_id='your-entry-id'
php please listings-management:sync "$listing_entry_id" --silo=uams --dry-run
```

The command reports what it would change for the `uams` silo. For a full pass of that silo, use `--all` in place of the entry ID. Keep `--dry-run` in either command.

## 5. Read the outcomes

The command prints the store code, silo, mode, action, and reason for each listing. In a dry run you see:

- `update` with the reason `Dry run, no write made`.
- `create` with the reason `Dry run, no listing created`.
- `noop` with `Listing already matches`.
- `review` where a person has to look.

A dry run reads from Google and leaves its listings unchanged. See [Outcomes and actions](Outcomes-and-actions.md) for the full list.

**Note:** the run signs in and reads the listing inventory, so the credentials and the account groups must be right.

## Go further

- [Going live for a brand](Going-live-for-a-brand.md): what to check before the silo writes.
- [Troubleshooting](Troubleshooting.md): what each outcome reason means.
