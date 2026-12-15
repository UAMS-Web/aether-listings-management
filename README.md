# Aether Listings Management

A Statamic add-on that syncs Google Business Profile listings for UAMS Statamic sites. Its package is `uams-web/aether-listings-management`, and its namespace, `UAMSWeb\Aether\People\ListingsManagement`, nests inside the prefix owned by [`aether-people`](https://github.com/UAMS-Web/aether-people).

It ships a Business Profile client and sync that decide, for each provider and location entry, whether to update a listing, create one or send it to review, and write only where a silo is live, plus one configuration file. It also reads the site's location and provider entries into listings and syncs one saved entry, queued from entry saves once the sync is switched on, or run by hand with `php please listings-management:sync`. With no rule bound for it, every provider is eligible for a listing, and with no source of special hours bound, none are written. With every switch off, the default, it registers no route, tag, permission, Control Panel screen or fieldtype, and no database table: the host site decides when it runs. Switching the sync on adds a settings page for each silo's mode, an activity log, a dashboard widget and the `manage listing sync` permission that opens them. The command which purges expired Google data has its scheduled run skipped until a feature has been switched on and migrated. Switching one on adds its database tables and the data retention settings. The work moves out of the host site under [`UAMS-Web/uams-statamic#419`](https://github.com/UAMS-Web/uams-statamic/issues/419).

The [wiki](https://github.com/UAMS-Web/aether-listings-management/wiki) holds the guides, the configuration reference and troubleshooting.

## Requirements

- PHP 8.4 or later
- Statamic 6.43.2 or later

`tests/Unit/ReadmeTest.php` fails when these drift from `composer.json`.

## Installation

```bash
composer require uams-web/aether-listings-management
```

The host application discovers the service provider through `extra.laravel.providers`. The add-on's settings publish with:

```bash
php artisan vendor:publish --tag=aether-listings-management-config
```

## Development

[The development guide](docs/DEVELOPMENT.md) covers running the add-on against a host application, and [the submission checklist](docs/SUBMISSION.md) covers Packagist and the Marketplace. `composer ci` runs the gate, and `AGENTS.md` lists what each script does.

## Namespace

`aether-people` owns `UAMSWeb\Aether\People\`, and this add-on's `UAMSWeb\Aether\People\ListingsManagement\` nests inside it. Each add-on maps its own prefix to its own `src/`, so this package's `src/` holds no code that belongs to `aether-people`, and `aether-people` keeps no `src/ListingsManagement` directory.

## License

MIT. See [`LICENSE`](LICENSE).
