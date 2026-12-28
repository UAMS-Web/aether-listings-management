<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\LockTimeoutException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\LockableFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\Facades\CP\Toast;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Symfony\Component\Process\Process;
use UAMSWeb\Aether\People\ListingsManagement\Access\Permissions;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Action;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Kind;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Outcome;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SyncItem;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ActivityController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\SettingsController;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\FileActivityLog;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\FileModeStore;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\StateFile;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ActivityLog;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ModeStore;
use UAMSWeb\Aether\People\ListingsManagement\Listings\OrphanListings;
use UAMSWeb\Aether\People\ListingsManagement\Listings\OrphanRecords;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncListingEntry;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncStep;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\SignedIn;

/**
 * The listing sync's Control Panel pages, and the modes and log behind them.
 *
 * @command  vendor/bin/pest tests/Integration/Sync/ControlPanelTest.php
 */
covers(SettingsController::class, ActivityController::class, OrphanListings::class, FileActivityLog::class, FileModeStore::class, StateFile::class, SyncStep::class, ServiceProvider::class, ListingSyncRunner::class, Permissions::class, Client::class);

beforeEach(function (): void {
    ListingContent::site();
    ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    config()->set('queue.default', 'database');
});

/**
 * Sign in a user whose only permissions are these, from a role held in memory.
 */
function panelUser(string ...$permissions): void
{
    $role = Role::make();
    $user = User::make();

    if (! $role instanceof FileRole || ! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its roles and users in files.');
    }

    $role->handle('sync-editor');
    $role->permissions(['access cp', ...$permissions]);
    Role::shouldReceive('find')->andReturn($role);
    $user->id('sync-editor');
    $user->email('editor@example.com');
    $user->assignRole('sync-editor');

    test()->actingAs($user);
}

/**
 * A file in this test's own state directory.
 */
function statePath(string $name): string
{
    return Values::str(config('aether-listings-management.state_path')).'/'.$name;
}

/**
 * The address of one of the add-on's Control Panel routes.
 */
function panelUrl(string $name): string
{
    return Values::str(cp_route('listings-management.'.$name));
}

/**
 * The properties a Control Panel page was given.
 *
 * @return array<array-key, mixed>
 */
function pageProps(string $url, string $component): array
{
    $page = Values::arr(test()->get($url, ['X-Inertia' => 'true'])->assertOk()->json());

    expect($page['component'] ?? null)->toBe('listings-management::'.$component);

    return Values::arr($page['props'] ?? null);
}

/**
 * A step as the sync yields it.
 */
function loggedStep(string $code, ?Action $action, bool $written = false, string $reason = 'Because', ?string $silo = 'uams', bool $waiting = false): SyncStep
{
    $item = new SyncItem($code, Kind::Location, $silo);
    $outcome = $action instanceof Action ? new Outcome($item, Mode::Live, $action, $reason, written: $written) : null;

    return new SyncStep($item, Mode::Live, $outcome, $outcome instanceof Outcome ? null : $reason, $waiting);
}

/**
 * @param  list<array<array-key, mixed>>  $entries
 * @return list<mixed>
 */
function loggedCodes(array $entries): array
{
    return array_column($entries, 'store_code');
}

it('shows neither page, and takes no save, from a user without the permission', function (string $method, string $route): void {
    panelUser();

    $this->json($method, Values::str(cp_route($route)), ['modes' => ['uams' => 'off']])->assertForbidden();

    expect(app(ModeStore::class)->all())->toBe([]);
})->with([
    'the settings' => ['GET', 'listings-management.settings'],
    'the log' => ['GET', 'listings-management.activity'],
    'a save' => ['POST', 'listings-management.settings.update'],
    'queue-all' => ['POST', 'listings-management.queue-all'],
]);

it('shows each silo with its mode and says only whether the credentials are set', function (): void {
    panelUser('manage listing sync');
    config()->set('aether-listings-management.credentials', ['client_id' => 'client-id-value', 'client_secret' => 'client-secret-value', 'refresh_token' => 'refresh-token-value']);

    $props = pageProps(panelUrl('settings'), 'Settings');

    expect($props['silos'])->toBe([
        ['name' => 'uams', 'brand' => null, 'providerAccount' => 'accounts/102', 'locationAccount' => 'accounts/101', 'mode' => 'live'],
        ['name' => 'partner', 'brand' => 'partner', 'providerAccount' => 'accounts/202', 'locationAccount' => 'accounts/201', 'mode' => 'off'],
    ])
        ->and([$props['credentialsSet'], $props['production'], $props['unreadable']])->toBe([true, true, false])
        ->and([$props['notProduction'], $props['productionFix']])->toBe(['', ''])
        ->and([$props['saveUrl'], $props['queueUrl'], $props['activityUrl']])->toBe([panelUrl('settings.update'), panelUrl('queue-all'), panelUrl('activity')])
        ->and(json_encode($props))->not->toContain('client-id-value', 'client-secret-value', 'refresh-token-value');
});

it('says why the site is not production', function (): void {
    panelUser('manage listing sync');
    config()->set('aether-listings-management.production_host', '');

    $props = pageProps(panelUrl('settings'), 'Settings');

    expect([$props['production'], $props['notProduction'], $props['productionFix']])->toBe([false, 'BUSINESS_PROFILE_PRODUCTION_HOST is not set', '']);
});

it('has a mode saved on the page take effect on the next run', function (): void {
    panelUser('manage listing sync');
    $google = ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old']]]);

    $this->post(panelUrl('settings.update'), ['modes' => ['uams' => 'off', 'partner' => 'dry-run', 'nobody' => 'live']])->assertRedirect();
    app(ListingSyncRunner::class)->run('clinical_locations-west');

    expect($google->requests)->toBe([])
        ->and(app(ModeStore::class)->all())->toBe(['uams' => 'off', 'partner' => 'dry-run'])
        ->and(Toast::toArray())->toContain(['message' => 'Silo modes saved.', 'type' => 'success', 'duration' => null])
        ->and(app(Silos::class)->mode('uams'))->toBe(Mode::Off)
        ->and(app(Silos::class)->mode('partner'))->toBe(Mode::DryRun);

    $this->post(panelUrl('settings.update'), ['modes' => ['uams' => 'live']])->assertRedirect();
    app(ListingSyncRunner::class)->run('clinical_locations-west');

    expect(ListingContent::sent($google, 'PATCH', '/locations/1'))->toHaveCount(1);
});

it('refuses a mode that is none', function (mixed $modes): void {
    panelUser('manage listing sync');

    $this->postJson(panelUrl('settings.update'), ['modes' => $modes])->assertUnprocessable();

    expect(app(ModeStore::class)->all())->toBe([]);
})->with(['an unknown one' => [['uams' => 'on']], 'not a list' => ['live']]);

it('turns every silo off while the saved modes cannot be read, and says so', function (): void {
    panelUser('manage listing sync');
    app(ModeStore::class)->save(['uams' => 'live']);
    File::put(statePath('modes.json'), 'not json');
    $spy = Log::spy();

    expect(app(Silos::class)->mode('uams'))->toBe(Mode::Off)
        ->and(pageProps(panelUrl('settings'), 'Settings')['unreadable'])->toBeTrue();
    $spy->shouldHaveReceived('error')->with('Saved listing sync modes could not be read, so every silo is off.');

    // A save of one silo keeps the others off, whatever configuration says
    $this->post(panelUrl('settings.update'), ['modes' => ['partner' => 'dry-run']])->assertRedirect();

    expect(app(ModeStore::class)->all())->toBe(['uams' => 'off', 'partner' => 'dry-run']);
});

it('saves only what the page changed over what is saved', function (): void {
    panelUser('manage listing sync');
    app(ModeStore::class)->save(['uams' => 'off']);

    $this->post(panelUrl('settings.update'), ['modes' => ['partner' => 'dry-run']])->assertRedirect();
    $this->postJson(panelUrl('settings.update'), ['modes' => []])->assertRedirect();

    expect(app(ModeStore::class)->all())->toBe(['uams' => 'off', 'partner' => 'dry-run']);
    $this->postJson(panelUrl('settings.update'), [])->assertUnprocessable();
});

it('keeps both silo changes when two settings saves overlap', function (): void {
    panelUser('manage listing sync');
    $store = app(ModeStore::class);
    $store->save(['uams' => 'live', 'partner' => 'off']);

    $controller = app(SettingsController::class);
    $silos = app(Silos::class);
    $request = static fn (array $modes): Request => Request::create(panelUrl('settings.update'), 'POST', ['modes' => $modes]);
    $turnOff = static function () use ($controller, $request, $silos, $store): void {
        $controller->update($request(['uams' => 'off']), $silos, $store);
        expect($store->all())->toBe(['uams' => 'off', 'partner' => 'off']);
    };
    // Complete the second save as the first is about to persist its changes.
    $overlapping = new readonly class($store, $turnOff) implements ModeStore
    {
        public function __construct(private ModeStore $store, private Closure $beforeSave) {}

        public function all(): ?array
        {
            return $this->store->all();
        }

        public function save(array $modes, array $ifUnreadable = []): void
        {
            ($this->beforeSave)();
            $this->store->save($modes, $ifUnreadable);
        }
    };

    $controller->update($request(['partner' => 'dry-run']), $silos, $overlapping);

    expect($store->all())->toBe(['uams' => 'off', 'partner' => 'dry-run'])
        ->and(app(Silos::class)->mode('uams'))->toBe(Mode::Off);
});

it('excludes another save while reading and replacing saved modes', function (): void {
    $store = app(ModeStore::class);
    $store->save(['uams' => 'off']);

    $path = statePath('modes.json');
    $other = new LockableFile($path.'.lock', 'c');
    $files = new Filesystem;

    try {
        $mock = File::partialMock();
        $mock->shouldReceive('get')->once()->with($path)->andReturnUsing(
            static function () use ($other): string {
                expect(fn () => $other->getExclusiveLock())->toThrow(LockTimeoutException::class);

                return '{"uams":"off"}';
            },
        );
        $mock->shouldReceive('replace')->once()->with($path, '{"uams":"off","partner":"dry-run"}')->andReturnUsing(
            static function (string $path, string $contents) use ($files, $other): void {
                expect(fn () => $other->getExclusiveLock())->toThrow(LockTimeoutException::class);
                $files->replace($path, $contents);
            },
        );

        $store->save(['partner' => 'dry-run']);

        expect($other->getExclusiveLock())->toBe($other)
            ->and($files->get($path))->toBe('{"uams":"off","partner":"dry-run"}');
    } finally {
        $other->close();
    }
});

it('waits for another process that holds the lock', function (): void {
    $store = app(ModeStore::class);
    $store->save(['uams' => 'off']);

    $hold = '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked"; usleep(700000);';
    $other = new Process([PHP_BINARY, '-r', $hold, statePath('modes.json').'.lock']);
    $other->start();
    $other->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'locked'));

    $store->save(['partner' => 'dry-run']);
    $other->wait();

    expect($store->all())->toBe(['uams' => 'off', 'partner' => 'dry-run']);
});

it('treats a state file it cannot open as unreadable, without throwing', function (): void {
    File::ensureDirectoryExists(statePath('modes.json'));
    $spy = Log::spy();

    expect(app(ModeStore::class)->all())->toBeNull()
        ->and(app(Silos::class)->mode('uams'))->toBe(Mode::Off);
    $spy->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => $message === 'Listing sync state file could not be opened.'
        && $context['path'] === statePath('modes.json') && $context['error'] !== '');
});

it('reads values that are not what it wrote as empty ones', function (): void {
    panelUser('manage listing sync');
    File::ensureDirectoryExists(dirname(statePath('modes.json')));
    File::put(statePath('modes.json'), '{"uams":5}');
    File::put(statePath('activity.json'), '{"recent":["junk"],"attention":{}}');

    expect(app(ModeStore::class)->all())->toBe(['uams' => '5'])
        ->and(app(ActivityLog::class)->recent())->toBe([[]])
        ->and(pageProps(panelUrl('activity'), 'Activity')['recent'])->toBe([['time' => '']])
        ->and(new SyncStep(new SyncItem('a', Kind::Location, 'uams'), Mode::Live, null, null, false)->reason())->toBe('');
});

it('names a numbered silo as text', function (): void {
    panelUser('manage listing sync');
    config()->set('aether-listings-management.silos', [7 => ['accounts' => ['location' => 'accounts/701', 'provider' => 'accounts/702']]]);

    expect(pageProps(panelUrl('settings'), 'Settings')['silos'])->toBe([['name' => '7', 'brand' => null, 'providerAccount' => 'accounts/702', 'locationAccount' => 'accounts/701', 'mode' => 'off']])
        ->and(pageProps(panelUrl('activity'), 'Activity')['silos'])->toBe(['7']);
});

it('leaves every listing of a run that cannot reach Google in error', function (): void {
    ListingContent::google(static fn (): HttpResponse => new HttpResponse(401, '{"error":{"message":"Token revoked"}}'));

    expect(fn () => app(ListingSyncRunner::class)->run('clinical_locations-west'))->toThrow(ApiException::class);

    expect(loggedCodes(app(ActivityLog::class)->attention()))->toBe(['west'])
        ->and(app(ActivityLog::class)->attention()[0])->toMatchArray(['action' => 'error', 'entry' => 'clinical_locations-west']);
});

it('keeps its files under storage where no directory is named', function (): void {
    config()->set('aether-listings-management.state_path');
    File::delete(storage_path('statamic/listings-management/modes.json'));

    app(ModeStore::class)->save(['uams' => 'off']);

    expect(File::get(storage_path('statamic/listings-management/modes.json')))->toBe('{"uams":"off"}');
    File::delete(storage_path('statamic/listings-management/modes.json'));
});

it('queues everything from the page', function (): void {
    panelUser('manage listing sync');
    Bus::fake([SyncListingEntry::class]);

    $this->post(panelUrl('queue-all'))->assertRedirect();

    Bus::assertDispatchedTimes(SyncListingEntry::class, 1);
});

it('says what queue-all did', function (string $connection, string $mode, string $said): void {
    panelUser('manage listing sync');
    Bus::fake([SyncListingEntry::class]);
    config()->set('queue.default', $connection);
    app(ModeStore::class)->save(['uams' => $mode]);

    $this->post(panelUrl('queue-all'))->assertRedirect();

    expect(json_encode(Toast::toArray()))->toContain($said);
})->with([
    'queued' => ['database', 'live', 'Queued a sync for 1 providers and locations.'],
    'silos off' => ['database', 'off', 'Nothing to queue'],
    'no worker queue' => ['sync', 'live', 'keeps no jobs'],
]);

it('keeps every review and error entry through more routine entries than the log keeps, until a settled run', function (): void {
    $log = app(ActivityLog::class);
    $log->record(loggedStep('a', Action::Review), 'one');
    $log->record(loggedStep('b', Action::Error), 'two');
    $log->record(loggedStep('c', null), 'three');

    for ($i = 0; $i <= FileActivityLog::RECENT; $i++) {
        $log->record(loggedStep('routine-'.$i, Action::Update, true), 'many');
    }

    expect(loggedCodes($log->attention()))->toBe(['c', 'b', 'a'])
        ->and($log->recent())->toHaveCount(FileActivityLog::RECENT)
        ->and(loggedCodes($log->recent())[0])->toBe('routine-'.FileActivityLog::RECENT);

    // A dry run and a wait settle nothing
    $log->record(loggedStep('a', Action::Update), 'one');
    $log->record(loggedStep('b', null, waiting: true), 'two');

    expect(loggedCodes($log->attention()))->toBe(['c', 'b', 'a']);

    $log->record(loggedStep('a', Action::Update, true), 'one');
    $log->record(loggedStep('b', Action::Noop), 'two');
    $log->record(loggedStep('c', Action::Skip), 'three');

    expect($log->attention())->toBe([])
        // A listing that already matched has no line of its own
        ->and(loggedCodes(array_slice($log->recent(), 0, 3)))->toBe(['c', 'a', 'b']);
});

it('holds one entry a store code, the newest', function (): void {
    $log = app(ActivityLog::class);
    $log->record(loggedStep('1', Action::Review, reason: 'first'), 'one');
    $log->record(loggedStep('2', Action::Review), 'two');
    $log->record(loggedStep('1', Action::Error, reason: 'second'), 'one');

    expect(loggedCodes($log->attention()))->toBe(['1', '2'])->and($log->attention()[0]['reason'])->toBe('second')
        ->and(FileActivityLog::RECENT)->toBe(300);
});

it('writes each entry in full, with no credential', function (): void {
    config()->set('aether-listings-management.credentials', ['client_id' => 'the-id', 'client_secret' => 'the-secret', 'refresh_token' => 'the-token']);
    $this->travelTo('2030-01-02 03:04:05 UTC');
    $log = app(ActivityLog::class);

    $log->record(loggedStep('west', Action::Error, reason: 'Refused the-id the-secret the-token'), 'clinical_locations-west');
    $log->record(loggedStep('east', null, silo: null, waiting: true), 'clinical_locations-east');

    $entry = ['time' => 1893553445, 'store_code' => 'west', 'silo' => 'uams', 'mode' => 'live', 'action' => 'error', 'reason' => 'Refused [redacted] [redacted] [redacted]', 'entry' => 'clinical_locations-west'];

    expect($log->attention())->toBe([$entry])
        ->and($log->recent())->toBe([['time' => 1893553445, 'store_code' => 'east', 'silo' => '', 'mode' => 'live', 'action' => 'skip', 'reason' => 'Because', 'entry' => 'clinical_locations-east'], $entry]);
});

it('leaves the Google access token out of the stored and displayed activity', function (): void {
    panelUser('manage listing sync');
    config()->set('aether-listings-management.modes.uams', 'dry-run');
    $token = 'fake+/access-token';
    $encoded = rawurlencode($token);
    $google = new FakeTransport(static fn (string $method, string $url): HttpResponse => str_ends_with($url, '/token')
        ? FakeTransport::json(['access_token' => $token])
        : FakeTransport::json(['error' => ['message' => "Rejected bearer {$token} ({$encoded})"]], 401));
    app()->instance(Transport::class, $google);

    expect(fn () => app(ListingSyncRunner::class)->run('clinical_locations-west'))->toThrow(ApiException::class);
    expect($google->apiRequests()[0]['headers']['Authorization'])->toBe('Bearer '.$token)
        ->and($google->writes())->toBe([]);

    $attention = Values::arr(pageProps(panelUrl('activity'), 'Activity')['attention'] ?? null);
    $entry = Values::arr($attention[0] ?? null);
    expect($entry['reason'] ?? null)->toBe('Google API GET failed (401): Rejected bearer [redacted] ([redacted])')
        ->and(File::get(statePath('activity.json')))->not->toContain($token, $encoded);
});

it('starts over from a log it cannot read, and never fails a run', function (): void {
    $log = app(ActivityLog::class);
    $path = statePath('activity.json');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, 'not json');
    $spy = Log::spy();

    panelUser('manage listing sync');

    expect($log->recent())->toBe([])->and($log->readable())->toBeFalse()
        ->and(pageProps(panelUrl('activity'), 'Activity')['unreadable'])->toBeTrue();
    $log->record(loggedStep('west', Action::Update, true), 'one');
    expect(loggedCodes($log->recent()))->toBe(['west']);
    $spy->shouldHaveReceived('warning')->with('Listing sync activity log could not be read, so it starts over.');

    // A reason that is no text cannot be written
    $log->record(loggedStep('east', Action::Update, true, "\xB1"), 'two');

    expect(loggedCodes($log->recent()))->toBe(['west']);
    $spy->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'Listing sync activity could not be logged.'
        && $context['entry'] === 'two' && $context['store_code'] === 'east' && $context['error'] !== '');
});

it('logs what a run did and lists it by action and silo', function (): void {
    panelUser('manage listing sync');
    config()->set('app.timezone', 'America/Chicago');
    $this->travelTo('2030-01-02 15:04:00 UTC');
    ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old']]]);

    app(ListingSyncRunner::class)->run('clinical_locations-west');
    app(ActivityLog::class)->record(loggedStep('far', Action::Review, silo: 'partner'), 'far');

    $url = panelUrl('activity');
    $all = pageProps($url, 'Activity');
    $listed = static fn (array $props, string $list): array => loggedCodes(array_values(array_map(Values::arr(...), Values::arr($props[$list] ?? null))));

    expect($listed($all, 'recent'))->toBe(['far', 'west'])
        ->and(Values::arr(Values::arr($all['recent'])[1] ?? null))->toMatchArray(['time' => '2030-01-02 09:04', 'action' => 'update', 'silo' => 'uams', 'entry' => 'clinical_locations-west'])
        ->and($all['actions'])->toBe(['skip', 'update', 'create', 'review', 'error', 'deferred', 'close'])
        ->and($all['silos'])->toBe(['uams', 'partner'])
        ->and($all['unreadable'])->toBeFalse()
        ->and([$all['action'], $all['silo'], $all['url'], $all['settingsUrl']])->toBe(['', '', $url, panelUrl('settings')]);

    $reviews = pageProps($url.'?action=review', 'Activity');
    $ours = pageProps($url.'?silo=uams', 'Activity');
    $neither = pageProps($url.'?action=review&silo=uams', 'Activity');
    $unknown = pageProps($url.'?action=nothing', 'Activity');

    // A filtered list is still a list
    expect(array_keys(Values::arr($ours['recent'])))->toBe([0]);

    expect([$listed($reviews, 'recent'), $listed($reviews, 'attention'), $reviews['action']])->toBe([['far'], ['far'], 'review'])
        ->and([$listed($ours, 'recent'), $listed($ours, 'attention'), $ours['silo']])->toBe([['west'], [], 'uams'])
        ->and([$listed($neither, 'recent'), $listed($neither, 'attention')])->toBe([[], []])
        ->and($listed($unknown, 'recent'))->toBe(['far', 'west']);
});

it('records a listing held back for a person', function (): void {
    ListingContent::listings([]);
    config()->set('aether-listings-management.silos.uams.accounts.location', 'accounts/999');

    app(ListingSyncRunner::class)->run('clinical_locations-west');

    expect(loggedCodes(app(ActivityLog::class)->attention()))->toBe(['west']);
});

it('lists its two pages in the navigation behind the permission, and no screen of a feature that is off', function (): void {
    // A role may hold a permission for a screen this site has switched off
    SignedIn::as($this, 'manage listing sync', 'view reviews', 'view performance metrics');

    $listed = SignedIn::navigation();

    expect(array_keys($listed))->toBe(['Listings Management'])
        ->and($listed['Listings Management']['children'])->toBe([
            ['Listings Sync', panelUrl('settings'), 'sync', 'manage listing sync'],
            ['Listings Sync Log', panelUrl('activity'), 'file-content-list', 'manage listing sync'],
        ]);

    expect(array_column(Values::arr(pageProps(panelUrl('index'), 'Landing')['screens'] ?? null), 'title'))->toBe(['Listings Sync', 'Listings Sync Log']);
});

it('does not hold a rate-limited run for a person', function (): void {
    ListingContent::google(static fn (): HttpResponse => new HttpResponse(429, '{"error":{"message":"Slow down"}}'));

    expect(fn () => app(ListingSyncRunner::class)->run('clinical_locations-west'))->toThrow(RateLimitedException::class)
        ->and(app(ActivityLog::class)->attention())->toBe([]);
});

it('lists the orphaned listings on the activity page, filtered by silo, with the days left', function (): void {
    $this->travelTo('2030-01-20 12:00:00 UTC');
    $records = app(OrphanRecords::class);
    $row = static fn (string $silo): array => ['kind' => 'location', 'silo' => $silo, 'location' => 'x', 'provider' => null, 'slugs' => ['x', '', '']];
    $records->remember(['west' => $row('uams'), 'far' => $row('partner'), 'gone' => $row('uams')]);
    $records->record([
        'west' => ['cause' => 'unpublished', 'since' => Carbon::parse('2030-01-15 12:00:00 UTC')->getTimestamp(), 'closed' => null],
        'far' => ['cause' => 'deleted', 'since' => Carbon::parse('2030-01-01 12:00:00 UTC')->getTimestamp(), 'closed' => Carbon::parse('2030-01-15 12:00:00 UTC')->getTimestamp()],
        'unlisted' => ['cause' => 'deleted', 'since' => 1, 'closed' => null],
    ]);
    panelUser('manage listing sync');
    $url = panelUrl('activity');

    $all = pageProps($url, 'Activity');
    $ours = pageProps($url.'?silo=uams', 'Activity');

    expect(array_column(Values::arr($all['orphans']), 'store_code'))->toBe(['far', 'west'])
        ->and(Values::arr(Values::arr($all['orphans'])[1] ?? null))->toMatchArray(['silo' => 'uams', 'cause' => 'unpublished', 'days_left' => 9, 'closed' => null])
        ->and(Values::arr(Values::arr($all['orphans'])[0] ?? null))->toMatchArray(['days_left' => 0, 'closed' => '2030-01-15'])
        ->and(array_column(Values::arr($ours['orphans']), 'store_code'))->toBe(['west'])
        ->and(array_keys(Values::arr($ours['orphans'])))->toBe([0])
        ->and(Values::arr(Values::arr($all['orphans'])[1] ?? null)['since'] ?? null)->toBe('2030-01-15')
        ->and($all['orphansUnreadable'])->toBeFalse();

    File::put(statePath('orphans.json'), 'not json');

    expect(pageProps($url, 'Activity'))->toMatchArray(['orphans' => [], 'orphansUnreadable' => true]);
});
