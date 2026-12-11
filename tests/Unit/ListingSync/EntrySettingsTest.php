<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\ListingSync\EntrySettings;

covers(EntrySettings::class);

it('uses the installed handles and root when no overrides are supplied', function (): void {
    expect(get_object_vars(EntrySettings::fromConfig(null)))->toBe([
        'locationCollection' => 'clinical_locations',
        'providerCollection' => 'people',
        'organizationCollection' => 'organizations',
        'providerLocationsField' => 'clinical_locations',
        'publicSite' => 'health',
        'publicRoot' => 'https://uamshealth.com',
    ]);
});

it('keeps the default for omitted settings and trims the configured root', function (): void {
    $settings = EntrySettings::fromConfig([
        'provider_collection' => 'physicians',
        'provider_locations_field' => 'clinics',
        'public_root' => 'https://example.test/directory//',
    ]);

    expect($settings->locationCollection)->toBe('clinical_locations')
        ->and($settings->providerCollection)->toBe('physicians')
        ->and($settings->providerLocationsField)->toBe('clinics')
        ->and($settings->publicRoot)->toBe('https://example.test/directory');
});
