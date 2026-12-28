<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Statamic\CP\Navigation\Nav as Navigation;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntryScheduleReached;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\User;
use Statamic\Providers\AddonServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Access\Permissions;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewPolicy;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\FieldMapper;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\PerformanceGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ProductionCheck;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\V4ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Console\ImportListingReviews;
use UAMSWeb\Aether\People\ListingsManagement\Console\OrphanListingsCommand;
use UAMSWeb\Aether\People\ListingsManagement\Console\PurgeExpiredData;
use UAMSWeb\Aether\People\ListingsManagement\Console\SweepListingReviews;
use UAMSWeb\Aether\People\ListingsManagement\Console\SyncListings;
use UAMSWeb\Aether\People\ListingsManagement\Console\SyncPerformanceMetrics;
use UAMSWeb\Aether\People\ListingsManagement\ControlPanel\Screens;
use UAMSWeb\Aether\People\ListingsManagement\Dashboard\ListingSyncWidget;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ActivityController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ListingsManagementController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\PerformanceController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ReplyTemplatesController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ReviewAssignmentsController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ReviewsController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\SettingsController;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\CacheCreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\FileActivityLog;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\FileListingRecords;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\FileModeStore;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\FileOrphanRecords;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\HttpClientTransport;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\StateFile;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ActivityLog;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ContentSettings;
use UAMSWeb\Aether\People\ListingsManagement\Listings\DispatchListingSync;
use UAMSWeb\Aether\People\ListingsManagement\Listings\EntryReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Listings\EveryProviderQualifies;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingEntryMatcher;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingRecords;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ModeStore;
use UAMSWeb\Aether\People\ListingsManagement\Listings\OrphanListings;
use UAMSWeb\Aether\People\ListingsManagement\Listings\OrphanRecords;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ProviderEligibility;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SpecialHoursSource;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncBackoff;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Performance\EntryListingDirectory;
use UAMSWeb\Aether\People\ListingsManagement\Performance\ListingDirectory;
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
        // Bound whatever the switches say: nothing is read until a silo has a mode
        $this->bindListingSync();
        // By hand, whatever the switches say: only a silo with a mode is written
        $this->commands([SyncListings::class, OrphanListingsCommand::class]);
        // A dashboard that lists a widget nothing registered fails to load, and a
        // site's environments share its config: the widget hides itself instead
        ListingSyncWidget::register();
        $this->bootNavigation();

        if ($this->switchedOn('sync')) {
            $this->bootControlPanel();
            Event::listen([EntrySaved::class, EntryScheduleReached::class], DispatchListingSync::class);
            Event::listen(JobExceptionOccurred::class, SyncBackoff::class);
            $this->scheduleOrphanClosing();
        }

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
            $this->bindReviewImport();
            $this->commands([ImportListingReviews::class, SweepListingReviews::class]);
            $this->scheduleReviewSweep();
            Gate::policy(StoredReview::class, ReviewPolicy::class);
            $this->bootReviewPages();

            // A permission name asked about a review would be answered from the role alone,
            // with no regard to the user's scope, so it is refused: ask the policy's ability
            Gate::before(static fn (mixed $user, string $ability, array $arguments): ?bool => array_key_exists($ability, Permissions::review()) && ($arguments[0] ?? null) instanceof StoredReview ? false : null);
        }

        if ($performance) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations/performance');
            $this->app->bindIf(MetricStore::class, DatabaseMetricStore::class);
            $this->bindMetricSync();
            $this->commands([SyncPerformanceMetrics::class]);
            $this->scheduleMetricSync();
            $this->bootPerformancePages();
        }

        Permissions::register($reviews, $performance);
        $this->registerSettingsBlueprint(RetentionSettings::blueprint());
    }

    /**
     * Add the Listings Management item to the Tools navigation, with each screen the user may open as a
     * child, and the landing screen the item opens.
     *
     * The item shows only to a user who may open at least one screen. A screen exists only where its
     * feature is switched on, so nothing is listed for a feature that is off.
     */
    private function bootNavigation(): void
    {
        $this->registerCpRoutes(static function (): void {
            Route::prefix('listings-management')->name('listings-management.')->group(static function (): void {
                Route::get('/', [ListingsManagementController::class, 'index'])->name('index');
            });
        });

        Nav::extend(static function (Navigation $nav): void {
            $screens = Screens::for(User::current());

            // The item is for a user with a screen to open
            if ($screens === []) {
                return;
            }

            $children = [];

            foreach ($screens as $screen) {
                $child = $nav->item($screen['title']);
                $child->route($screen['route']);
                $child->icon($screen['icon']);
                $child->can($screen['permission']);
                $children[] = $child;
            }

            $item = $nav->create(Screens::TITLE);
            $item->section('Tools');
            $item->route('listings-management.index');
            $item->icon(Screens::ICON);
            $item->children($children);
        });
    }

    /**
     * Add the listing sync's pages to the Control Panel, behind their permission.
     */
    private function bootControlPanel(): void
    {
        Permissions::registerSync();

        $this->registerCpRoutes(static function (): void {
            Route::middleware('can:'.Permissions::MANAGE_SYNC)->prefix('listings-management')->name('listings-management.')->group(static function (): void {
                Route::get('settings', [SettingsController::class, 'edit'])->name('settings');
                Route::post('settings', [SettingsController::class, 'update'])->name('settings.update');
                Route::post('queue-all', [SettingsController::class, 'queueAll'])->name('queue-all');
                Route::get('activity', [ActivityController::class, 'index'])->name('activity');
            });
        });
    }

    /**
     * Add the reviews page to the Control Panel. Its routes ask for `view reviews`, and each action
     * asks the policy about the review it names.
     */
    private function bootReviewPages(): void
    {
        $this->registerCpRoutes(static function (): void {
            Route::middleware('can:view reviews')->prefix('listings-management')->name('listings-management.')->group(static function (): void {
                Route::get('reviews', [ReviewsController::class, 'index'])->name('reviews');
                Route::post('reviews/reply', [ReviewsController::class, 'reply'])->name('reviews.reply');
                Route::post('reviews/delete-reply', [ReviewsController::class, 'deleteReply'])->name('reviews.delete-reply');
                Route::post('reviews/acknowledge', [ReviewsController::class, 'acknowledge'])->name('reviews.acknowledge');
                Route::post('reviews/flag', [ReviewsController::class, 'flag'])->name('reviews.flag');
                Route::post('reviews/assign', [ReviewAssignmentsController::class, 'assignee'])->name('reviews.assign');
                Route::post('reviews/assign-approver', [ReviewAssignmentsController::class, 'approver'])->name('reviews.assign-approver');
                Route::post('reviews/draft', [ReviewsController::class, 'saveDraft'])->name('reviews.draft');
                Route::post('reviews/submit', [ReviewsController::class, 'submitDraft'])->name('reviews.submit');
                Route::post('reviews/approve', [ReviewsController::class, 'approveDraft'])->name('reviews.approve');
                Route::post('reviews/reject', [ReviewsController::class, 'rejectDraft'])->name('reviews.reject');
                Route::post('reviews/send', [ReviewsController::class, 'sendDraft'])->name('reviews.send');
                Route::get('reviews/history', [ReviewsController::class, 'history'])->name('reviews.history');
                Route::get('reviews/templates', [ReplyTemplatesController::class, 'index'])->name('reviews.templates');
                Route::post('reviews/templates', [ReplyTemplatesController::class, 'save'])->name('reviews.templates.save');
                Route::post('reviews/templates/delete', [ReplyTemplatesController::class, 'delete'])->name('reviews.templates.delete');
            });
        });

    }

    /**
     * Add the statistics dashboard to the Control Panel, behind its permission.
     */
    private function bootPerformancePages(): void
    {
        $this->app->bindIf(ListingDirectory::class, static fn (Application $app): ListingDirectory => new EntryListingDirectory(ContentSettings::fromConfig(config('aether-listings-management.content')), $app->make(Silos::class)));

        $this->registerCpRoutes(static function (): void {
            Route::middleware('can:view performance metrics')->prefix('listings-management')->name('listings-management.')->group(static function (): void {
                Route::get('performance', [PerformanceController::class, 'index'])->name('performance');
            });

            Route::middleware('can:export performance metrics')->prefix('listings-management')->name('listings-management.')->group(static function (): void {
                Route::get('performance/export', [PerformanceController::class, 'export'])->name('performance.export');
            });
        });

    }

    /**
     * A file of the add-on's own state, under storage unless the host names a directory.
     */
    private static function stateFile(string $name): StateFile
    {
        $directory = Values::str(config('aether-listings-management.state_path'));

        // Not concatenated: a mutation run that drops the directory from a concatenation writes the files into
        // the working tree, which fails the run
        return new StateFile(sprintf('%s/%s', $directory === '' ? storage_path('statamic/listings-management') : $directory, $name));
    }

    /**
     * Bind the listing sync and the match from a Google listing to its entries,
     * each only where the site has not. Nothing is built until it is asked for.
     */
    private function bindListingSync(): void
    {
        $this->app->bindIf(Transport::class, HttpClientTransport::class);
        $this->app->bindIf(CreateQuotaStore::class, CacheCreateQuotaStore::class);
        $this->app->bindIf(Credentials::class, static fn (): Credentials => Credentials::fromConfig(config('aether-listings-management.credentials')));

        // Kept for the life of the process, so a queue worker reuses the token and the pace of reads
        $this->app->bindIf(Client::class, static fn (Application $app): Client => new Client(
            $app->make(Credentials::class),
            $app->make(Transport::class),
        ), true);

        $this->app->bindIf(ModeStore::class, static fn (): ModeStore => new FileModeStore(self::stateFile('modes.json')));
        $this->app->bindIf(ActivityLog::class, static function (Application $app): ActivityLog {
            $credentials = $app->make(Credentials::class);

            return new FileActivityLog(self::stateFile('activity.json'), [$credentials->clientId, $credentials->clientSecret, $credentials->refreshToken]);
        });

        $this->app->bindIf(ProductionCheck::class, static function (): ProductionCheck {
            $marker = Values::str(config('aether-listings-management.production_marker'));
            // Read here and never in the configuration file, which a cached configuration would freeze. A file that is
            // missing or cannot be read is null, which the check words as a reason
            $content = $marker !== '' && is_file($marker) ? file_get_contents($marker) : false;

            return ProductionCheck::of(
                Values::str(parse_url(Values::str(config('app.url')), PHP_URL_HOST)),
                Values::str(config('aether-listings-management.production_host')),
                base_path(),
                $marker,
                $content === false ? null : $content,
            );
        });

        $this->app->bindIf(Silos::class, static function (Application $app): Silos {
            $production = $app->make(ProductionCheck::class);
            $silos = Silos::fromConfig(
                config('aether-listings-management.silos'),
                config('aether-listings-management.modes'),
                $production->passes(),
            );
            $saved = $app->make(ModeStore::class)->all();

            // What was saved may have turned a silo off, so none runs until it reads again
            if ($saved === null) {
                Log::error('Saved listing sync modes could not be read, so every silo is off.');
            }

            return new Silos($silos->silos, $saved === null ? [] : array_replace($silos->modes, $saved), $silos->isProduction, $production->reason);
        });

        $this->app->bindIf(ProviderEligibility::class, EveryProviderQualifies::class);

        $this->app->bindIf(ListingEntryMatcher::class, static function (Application $app): ListingEntryMatcher {
            $mapping = Values::arr(config('aether-listings-management.mapping'));

            return new ListingEntryMatcher(
                new FieldMapper($mapping),
                $app->make(Silos::class),
                $app->make(ProviderEligibility::class),
                $mapping,
                ContentSettings::fromConfig(config('aether-listings-management.content')),
            );
        });

        $this->app->bindIf(ListingSyncEntries::class, static function (Application $app): ListingSyncEntries {
            $mapping = Values::arr(config('aether-listings-management.mapping'));

            return new ListingSyncEntries(
                $app->make(ListingEntryMatcher::class),
                new FieldMapper($mapping),
                $app->make(Silos::class),
                $mapping,
                $app->bound(SpecialHoursSource::class) ? $app->make(SpecialHoursSource::class) : null,
                ContentSettings::fromConfig(config('aether-listings-management.content')),
            );
        });

        $this->app->bindIf(OrphanRecords::class, static fn (): OrphanRecords => new FileOrphanRecords(self::stateFile('orphans.json')));
        $this->app->bindIf(ListingRecords::class, static fn (): ListingRecords => new FileListingRecords(self::stateFile('listings.json')));
        $this->app->bindIf(OrphanListings::class, static fn (Application $app): OrphanListings => new OrphanListings(
            $app->make(OrphanRecords::class),
            $app->make(ListingSyncEntries::class),
            ContentSettings::fromConfig(config('aether-listings-management.content')),
        ));

        $this->app->bindIf(ReviewListingLookup::class, EntryReviewListingLookup::class);
    }

    /**
     * Bind how the review import reads, where the site has not. The import itself
     * is built from what is bound.
     */
    private function bindReviewImport(): void
    {
        $this->app->bindIf(ReviewsGateway::class, static fn (Application $app): ReviewsGateway => new V4ReviewsGateway($app->make(Client::class)), true);

    }

    /**
     * Bind how the metrics run reads, where the site has not. The run itself is
     * built from what is bound.
     */
    private function bindMetricSync(): void
    {
        // Kept for the life of the process, so a queue worker keeps the pace of reads
        $this->app->bindIf(PerformanceGateway::class, static fn (Application $app): PerformanceGateway => new PerformanceGateway($app->make(Client::class)), true);
    }

    /**
     * Close the listings that have gone 14 days without a published entry, once a day.
     */
    private function scheduleOrphanClosing(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(OrphanListingsCommand::class)->dailyAt('05:00')->withoutOverlapping()
                // With a credential missing, a run could only fail
                ->when(fn (): bool => $this->app->make(Credentials::class)->isComplete());
        });
    }

    /**
     * Sweep the reviews every hour, on a site that supplies what the run needs.
     *
     * The first run of a day starts the sweep and each later one carries on where the last
     * stopped, so a day's rate limit or page cap is made up the same day. A run with nothing
     * left to sweep reads no page.
     */
    private function scheduleReviewSweep(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(SweepListingReviews::class)->hourly()
                // With a credential missing, a run could only fail
                ->when(fn (): bool => $this->app->make(Credentials::class)->isComplete() && $this->app->bound(ReviewListingLookup::class))
                // The lock a killed run leaves behind lapses before the next one
                ->withoutOverlapping(55);
        });
    }

    /**
     * Read the newly available days once a day, on a site that supplies what the run needs.
     */
    private function scheduleMetricSync(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(SyncPerformanceMetrics::class)->dailyAt('06:00')
                // With a credential missing, a run could only fail
                ->when(fn (): bool => $this->app->make(Credentials::class)->isComplete() && $this->app->bound(ReviewListingLookup::class));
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
