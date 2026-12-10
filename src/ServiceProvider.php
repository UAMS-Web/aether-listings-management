<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use Statamic\Providers\AddonServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Access\Permissions;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewPolicy;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\PerformanceGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\V4ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\Console\ImportListingReviews;
use UAMSWeb\Aether\People\ListingsManagement\Console\PurgeExpiredData;
use UAMSWeb\Aether\People\ListingsManagement\Console\SyncPerformanceMetrics;
use UAMSWeb\Aether\People\ListingsManagement\Import\ReviewImport;
use UAMSWeb\Aether\People\ListingsManagement\Import\SyncedListings;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Performance\MetricSync;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DatabaseMetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DatabaseReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\RetentionPolicy;
use UAMSWeb\Aether\People\ListingsManagement\Storage\RetentionSettings;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. Register the add-on's tags, fieldtypes, listeners, routes and
 * the like here, using the properties `AddonServiceProvider` documents, or in
 * `bootAddon()` for anything that needs Statamic booted first.
 */
class ServiceProvider extends AddonServiceProvider
{
    /**
     * The Vite build of the Control Panel assets, set in the constructor. `input`
     * and `publicDirectory` must match `vite.config.js`; the built files are
     * committed under `resources/dist`.
     *
     * @var array{input: list<string>, publicDirectory: string}
     */
    protected $vite;

    /**
     * Create the provider and set its Vite build.
     *
     * The build is assigned here and not as the property's default because a
     * coverage driver reports no executable line for a property default, so a
     * mutation run counts every mutant in it uncovered and never tests it.
     *
     * @param  Application  $app  The application the provider belongs to.
     */
    public function __construct($app)
    {
        parent::__construct($app);

        // Point Statamic at the Control Panel entry files and their public directory
        $this->vite = [
            'input' => [
                'resources/js/cp.js',
                'resources/css/cp.css',
            ],
            'publicDirectory' => 'resources/dist',
        ];
    }

    /**
     * Boot the add-on once Statamic has booted.
     */
    public function bootAddon(): void
    {
        $reviews = $this->switchedOn('reviews');
        $performance = $this->switchedOn('performance');

        $collecting = $reviews || $performance;

        // The purge outlives the switches: data stored while one was on still expires
        $this->app->bindIf(RetentionPolicy::class, RetentionSettings::class);
        $this->commands([PurgeExpiredData::class]);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($collecting): void {
            $event = $schedule->command(PurgeExpiredData::class)->hourly()
                // The lock a killed run leaves behind lapses before the next one
                ->withoutOverlapping(55);

            // A host that never switched a feature on has nothing to purge. Looked up
            // only when the purge is due, so booting reaches no database
            if (! $collecting) {
                $event->when(PurgeExpiredData::hasStoredData(...));
            }
        });

        // With both switches off the add-on registers nothing else
        if (! $collecting) {
            return;
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations/shared');

        if ($reviews) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations/reviews');
            $this->app->bindIf(ReviewStore::class, DatabaseReviewStore::class);
            $this->bindGoogle();
            $this->bindReviewImport();
            $this->commands([ImportListingReviews::class]);
            Gate::policy(StoredReview::class, ReviewPolicy::class);

            // A permission name asked about a review would be answered from the role alone,
            // with no regard to the user's scope, so it is refused: ask the policy's ability
            Gate::before(static fn (mixed $user, string $ability, array $arguments): ?bool => array_key_exists($ability, Permissions::review()) && ($arguments[0] ?? null) instanceof StoredReview ? false : null);
        }

        if ($performance) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations/performance');
            $this->app->bindIf(MetricStore::class, DatabaseMetricStore::class);
            $this->bindGoogle();
            $this->bindMetricSync();
            $this->commands([SyncPerformanceMetrics::class]);
            $this->scheduleMetricSync();
        }

        Permissions::register($reviews, $performance);
        $this->registerSettingsBlueprint(RetentionSettings::blueprint());
    }

    /**
     * Bind what reading from Google needs, each only where the site has not. The
     * site supplies the `Transport` and the `ReviewListingLookup`.
     */
    private function bindGoogle(): void
    {
        // Kept for the life of the process, so a queue worker reuses the token and the pace of reads
        $this->app->bindIf(Client::class, static fn (Application $app): Client => new Client(
            Credentials::fromConfig(config('aether-listings-management.credentials')),
            $app->make(Transport::class),
        ), true);

        $this->app->bindIf(SyncedListings::class, static fn (Application $app): SyncedListings => new SyncedListings(
            $app->make(Client::class),
            $app->make(ReviewListingLookup::class),
            // Only the account groups are read, so whether this is production changes nothing
            // @pest-mutate-ignore: FalseToTrue
            Silos::fromConfig(config('aether-listings-management.silos'), config('aether-listings-management.modes'), false),
        ));
    }

    /**
     * Bind the review import, each part only where the site has not.
     */
    private function bindReviewImport(): void
    {
        $this->app->bindIf(ReviewsGateway::class, static fn (Application $app): ReviewsGateway => new V4ReviewsGateway($app->make(Client::class)), true);

        $this->app->bindIf(ReviewImport::class, static fn (Application $app): ReviewImport => new ReviewImport(
            $app->make(SyncedListings::class),
            $app->make(ReviewsGateway::class),
            $app->make(ReviewStore::class),
        ));
    }

    /**
     * Bind the metrics run, each part only where the site has not.
     */
    private function bindMetricSync(): void
    {
        // Kept for the life of the process, so a queue worker keeps the pace of reads
        $this->app->bindIf(PerformanceGateway::class, static fn (Application $app): PerformanceGateway => new PerformanceGateway($app->make(Client::class)), true);

        $this->app->bindIf(MetricSync::class, static fn (Application $app): MetricSync => new MetricSync(
            $app->make(SyncedListings::class),
            $app->make(PerformanceGateway::class),
            $app->make(MetricStore::class),
        ));
    }

    /**
     * Read the newly available days once a day, on a site that supplies what the run needs.
     */
    private function scheduleMetricSync(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(SyncPerformanceMetrics::class)->dailyAt('06:00')
                ->when(fn (): bool => $this->app->bound(Transport::class) && $this->app->bound(ReviewListingLookup::class));
        });
    }

    /**
     * Whether the host switched a feature on in the add-on's config.
     *
     * @param  string  $feature  The config section.
     */
    private function switchedOn(string $feature): bool
    {
        return filter_var(config("aether-listings-management.{$feature}.enabled"), FILTER_VALIDATE_BOOL);
    }
}
