<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingSyncTestCase;

abstract class HostLookupTestCase extends ListingSyncTestCase
{
    /** @param Application $app The test application. */
    #[Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app->bind(ReviewListingLookup::class, static fn (): ReviewListingLookup => new class implements ReviewListingLookup
        {
            public function entriesFor(string $location): ?array
            {
                return $location === 'accounts/101/locations/1' ? ['locationEntryId' => 'host-location', 'providerEntryId' => null] : null;
            }
        });
    }
}

uses(HostLookupTestCase::class);

covers(ServiceProvider::class);

it('preserves a review lookup bound by the host before the add-on boots', function (): void {
    Http::fake([]);

    expect(app(ReviewListingLookup::class)->entriesFor('accounts/101/locations/1'))
        ->toBe(['locationEntryId' => 'host-location', 'providerEntryId' => null]);
    Http::assertNothingSent();
});
