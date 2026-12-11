# Aether Listings Management

A Statamic add-on that syncs Google Business Profile listings for UAMS Statamic sites. Its package is `uams-web/aether-listings-management`, and its namespace, `UAMSWeb\Aether\People\ListingsManagement`, nests inside the prefix owned by [`aether-people`](https://github.com/UAMS-Web/aether-people).

It ships a Business Profile client and sync that decide, for each provider and location entry, whether to update a listing, create one or send it to review, and write only where a silo is live, plus one configuration file. With the review and performance switches off, the default, it registers no route, tag, permission, Control Panel screen or fieldtype, and no database table: the host site calls it. Its one command, which purges expired Google data, has its scheduled run skipped until a feature has been switched on and migrated. Switching one on adds its database tables and the data retention settings. The work moves out of the host site under [`UAMS-Web/uams-statamic#419`](https://github.com/UAMS-Web/uams-statamic/issues/419).

The [wiki](https://github.com/UAMS-Web/aether-listings-management/wiki) holds the guides, the configuration reference and troubleshooting.

## Requirements

- PHP 8.4 or later
- Statamic 6.35 or later

`tests/Unit/ReadmeTest.php` fails when these drift from `composer.json`.

## Installation

```bash
composer require uams-web/aether-listings-management
```

The host application discovers the service provider through `extra.laravel.providers`. The add-on's settings publish with:

```bash
php artisan vendor:publish --tag=aether-listings-management-config
```

## Listing sync host bindings

The add-on matches published providers to their locations and uses the same match for review intake. The host can bind `ListingSync\ProviderEligibility` to exclude providers through its own rules. Without that binding, every published provider is eligible, subject to the listing exclusions and account checks.

Bind `ListingSync\SpecialHoursSource` to supply a location's special hours, including site-wide closures. Without it, the add-on leaves Google special hours alone. See [the configuration guide](https://github.com/UAMS-Web/aether-listings-management/wiki/Configuration#listing-sync-entries) for the collection handles and the public provider site.

## Development

[The development guide](docs/DEVELOPMENT.md) covers running the add-on against a host application, and [the submission checklist](docs/SUBMISSION.md) covers Packagist and the Marketplace. `composer ci` runs the gate, and `AGENTS.md` lists what each script does.

## Namespace

`aether-people` owns `UAMSWeb\Aether\People\`, and this add-on's `UAMSWeb\Aether\People\ListingsManagement\` nests inside it. Each add-on maps its own prefix to its own `src/`, so this package's `src/` holds no code that belongs to `aether-people`, and `aether-people` keeps no `src/ListingsManagement` directory.

## License

MIT. See [`LICENSE`](LICENSE).
