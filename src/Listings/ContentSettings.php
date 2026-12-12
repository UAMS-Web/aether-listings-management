<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * Where the host keeps the content listings are made from: the `content` section
 * of the add-on's configuration.
 */
final readonly class ContentSettings
{
    /**
     * @param  string  $locations  The collection of locations.
     * @param  string  $providers  The collection of providers.
     * @param  string  $organizations  The collection of brand organizations.
     * @param  string  $providerLocations  The field on a provider naming its locations.
     * @param  string  $publicSite  The site whose address a provider's listing links to.
     * @param  string  $productionRoot  The address that site has in production.
     * @param  string  $serviceLineField  The field on a location and on a provider that names its service lines.
     */
    public function __construct(
        public string $locations = 'clinical_locations',
        public string $providers = 'people',
        public string $organizations = 'organizations',
        public string $providerLocations = 'clinical_locations',
        public string $publicSite = 'health',
        public string $productionRoot = 'https://uamshealth.com',
        public string $serviceLineField = 'service_line',
    ) {}

    /**
     * Read the settings, taking the default for each one the host does not set.
     *
     * @param  mixed  $settings  The `content` setting.
     */
    public static function fromConfig(mixed $settings): self
    {
        $settings = Values::arr($settings);
        $defaults = new self;
        $read = static fn (string $key, string $default): string => Values::str($settings[$key] ?? $default);

        return new self(
            $read('locations', $defaults->locations),
            $read('providers', $defaults->providers),
            $read('organizations', $defaults->organizations),
            $read('provider_locations', $defaults->providerLocations),
            $read('public_site', $defaults->publicSite),
            $read('production_root', $defaults->productionRoot),
            $read('service_line_field', $defaults->serviceLineField),
        );
    }
}
