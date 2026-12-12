<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ContentSettings;

it('takes a default for each setting the host leaves unset', function (): void {
    expect(ContentSettings::fromConfig(null))->toEqual(new ContentSettings('clinical_locations', 'people', 'organizations', 'clinical_locations', 'health', 'https://uamshealth.com', 'service_line'));
});

it('reads each setting from its own key', function (): void {
    $settings = ContentSettings::fromConfig([
        'locations' => 'a',
        'providers' => 'b',
        'organizations' => 'c',
        'provider_locations' => 'd',
        'public_site' => 'e',
        'production_root' => 'f',
        'service_line_field' => 'g',
    ]);

    expect($settings)->toEqual(new ContentSettings('a', 'b', 'c', 'd', 'e', 'f', 'g'));
});

it('matches the defaults the configuration file ships', function (): void {
    $config = Values::arr(require __DIR__.'/../../../config/aether-listings-management.php');

    expect(ContentSettings::fromConfig($config['content'] ?? null))->toEqual(new ContentSettings);
});
