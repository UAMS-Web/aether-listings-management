<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\Listings\EntryReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Listings\EveryProviderQualifies;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingEntryMatcher;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ProviderEligibility;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SpecialHoursSource;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * What the add-on binds for the listing sync where the site binds nothing.
 *
 * @command  vendor/bin/pest tests/Integration/Listings/ListingBindingsTest.php
 */
covers(ServiceProvider::class);

beforeEach(function (): void {
    ListingContent::site();
    ListingContent::listings([]);
    app()->forgetInstance(ProviderEligibility::class);
});

it('binds each part of the listing sync', function (): void {
    expect(app(ProviderEligibility::class))->toBeInstanceOf(EveryProviderQualifies::class)
        ->and(app(ReviewListingLookup::class))->toBeInstanceOf(EntryReviewListingLookup::class)
        ->and(app(ListingEntryMatcher::class)->matchContent('accounts/101', 'nowhere'))->toBeNull()
        ->and(app(ListingSyncEntries::class)->items(ListingContent::entry('clinical_locations', 'west'))[0]->storeCode)->toBe('west');
});

it('runs a live silo as it is only on the production host', function (): void {
    expect(app(Silos::class)->mode('uams'))->toBe(Mode::Live);

    config()->set('aether-listings-management.production_host', 'other.example.test');

    expect(app(Silos::class)->mode('uams'))->toBe(Mode::DryRun);
});

it("hands the site's special hours source to the mapping", function (): void {
    app()->instance(SpecialHoursSource::class, new class implements SpecialHoursSource
    {
        public function rowsFor(Entry $location, mixed $rows): mixed
        {
            return [];
        }
    });
    $clinic = ListingContent::entry('clinical_locations', 'west', ['regular_hours' => [
        ['type' => 'weekday', 'days' => ['monday'], 'service_mode' => 'in_person', 'status' => 'open', 'time_span' => [['type' => 'new_set', 'open' => '08:00', 'close' => '17:00']]],
    ]]);

    expect(app(ListingSyncEntries::class)->items($clinic)[0]->fields)->toHaveKey('specialHours');
});
