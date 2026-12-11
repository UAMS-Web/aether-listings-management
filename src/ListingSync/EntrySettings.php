<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\ListingSync;

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/** The collections and public provider site used by the listing sync. */
final readonly class EntrySettings
{
    public const array DEFAULTS = [
        'location_collection' => 'clinical_locations',
        'provider_collection' => 'people',
        'organization_collection' => 'organizations',
        'provider_locations_field' => 'clinical_locations',
        'public_site' => 'health',
        'public_root' => 'https://uamshealth.com',
    ];

    private function __construct(
        public string $locationCollection,
        public string $providerCollection,
        public string $organizationCollection,
        public string $providerLocationsField,
        public string $publicSite,
        public string $publicRoot,
    ) {}

    public static function fromConfig(mixed $config): self
    {
        $settings = Values::arr($config) + self::DEFAULTS;

        return new self(
            Values::str($settings['location_collection']),
            Values::str($settings['provider_collection']),
            Values::str($settings['organization_collection']),
            Values::str($settings['provider_locations_field']),
            Values::str($settings['public_site']),
            rtrim(Values::str($settings['public_root']), '/'),
        );
    }
}
