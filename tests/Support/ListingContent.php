<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use Closure;
use RuntimeException;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\InMemoryCreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ProviderEligibility;

/**
 * The content and the Google account the listing tests run against.
 */
final class ListingContent
{
    /**
     * Write a production marker file outside the site's folder, and give its path.
     *
     * @param  string  $content  What the file holds.
     */
    public static function marker(string $content): string
    {
        $path = sys_get_temp_dir().'/alm-marker-'.bin2hex(random_bytes(8));
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * Set up a site with locations and providers, whose providers qualify by a toggle.
     */
    public static function site(): void
    {
        self::collections('clinical_locations', 'people', 'organizations');

        config()->set([
            'app.url' => 'https://sync.example.test',
            'cache.default' => 'array',
            'aether-listings-management.production_host' => 'sync.example.test',
            'aether-listings-management.production_marker' => self::marker(base_path()),
            'aether-listings-management.credentials' => ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh'],
            'aether-listings-management.modes' => ['uams' => 'live'],
            'aether-listings-management.silos' => [
                'uams' => ['brand' => null, 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/102']],
                'partner' => ['brand' => 'partner', 'accounts' => ['location' => 'accounts/201', 'provider' => 'accounts/202']],
            ],
            'aether-listings-management.mapping.location.street' => 'street',
            'aether-listings-management.mapping.location.city' => 'city',
            'aether-listings-management.mapping.location.state' => 'state',
            'aether-listings-management.mapping.location.postal_code' => 'postal',
        ]);
        Site::setSites([
            'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
            'health' => ['name' => 'UAMS Health', 'url' => 'https://uamshealth.com/', 'locale' => 'en_US'],
        ]);

        app()->instance(CreateQuotaStore::class, new InMemoryCreateQuotaStore);
        app()->instance(ProviderEligibility::class, new class implements ProviderEligibility
        {
            public function qualifies(Entry $provider): bool
            {
                return $provider->get('clinical_role_query') === true;
            }
        });
    }

    /**
     * Make the collections content is saved in.
     */
    public static function collections(string ...$handles): void
    {
        foreach ($handles as $handle) {
            $collection = Collection::make($handle);
            $collection->sites(['default']);

            if ($handle === 'clinical_locations') {
                $collection->structureContents(['root' => false]);
            }

            $collection->save();
        }
    }

    /**
     * Save an entry whose id is its collection and slug.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function entry(string $collection, string $slug, array $fields = [], bool $published = true): Entry
    {
        $entry = new Entry;
        $entry->collection($collection);
        $entry->id($collection.'-'.$slug);
        $entry->locale('default');
        $entry->slug($slug);
        $entry->published($published);
        $entry->data($fields + ['title' => ucfirst($slug)]);
        $entry->saveQuietly();

        return $entry;
    }

    /** @return array<string, mixed> The fields a provider's name is read from. */
    public static function personName(): array
    {
        return [
            'full_name_with_credentials' => 'Jane Doe, MD',
            'first_name' => ['text' => 'Jane'],
            'last_name' => ['text' => 'Doe'],
            'no_middle_name' => true,
            'no_nickname' => true,
            'no_generational_suffix' => true,
        ];
    }

    /** @return array{street: string, city: string, state: string, postal: string} */
    public static function address(): array
    {
        return ['street' => '1 Main St', 'city' => 'Little Rock', 'state' => 'AR', 'postal' => '72201'];
    }

    /**
     * Answer Google's requests from the test.
     *
     * @param  Closure(string, string, array<array-key, mixed>, array<array-key, mixed>): ?HttpResponse  $route  Method, path, query and body.
     */
    public static function google(Closure $route): FakeTransport
    {
        $transport = new FakeTransport(static function (string $method, string $url, ?string $body) use ($route): ?HttpResponse {
            $path = (string) parse_url($url, PHP_URL_PATH);

            if ($path === '/token') {
                return null;
            }

            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            return $route($method, $path, $query, (array) json_decode((string) $body, true))
                ?? throw new RuntimeException("Unexpected Google request {$method} {$path}");
        });

        app()->instance(Transport::class, $transport);

        return $transport;
    }

    /**
     * Google holding the given listings, each account group with its own.
     *
     * @param  array<string, list<array<string, mixed>>>  $groups
     */
    public static function listings(array $groups, int $patchStatus = 200): FakeTransport
    {
        return self::google(static function (string $method, string $path, array $query) use ($groups, &$patchStatus): ?HttpResponse {
            if ($path === '/v1/accounts') {
                return self::accounts(...array_keys($groups));
            }

            if (preg_match('~\A/v1/(accounts/[0-9]+)/locations\z~', $path, $match) === 1) {
                if ($method === 'POST') {
                    return FakeTransport::json(['name' => 'locations/100']);
                }

                $listings = $groups[$match[1]] ?? [];

                if (isset($query['filter'])) {
                    $listings = array_values(array_filter($listings, static fn (array $listing): bool => $query['filter'] === 'storeCode='.json_encode($listing['storeCode'] ?? null)));
                }

                return FakeTransport::json(['locations' => $listings]);
            }

            foreach ($groups as $listings) {
                foreach ($listings as $listing) {
                    if (! isset($listing['name']) || $path !== '/v1/'.Values::str($listing['name'])) {
                        continue;
                    }

                    if ($method === 'PATCH' && $patchStatus !== 200) {
                        $failed = $patchStatus;
                        $patchStatus = 200;

                        return FakeTransport::json(['error' => ['message' => 'Per-minute limit']], $failed);
                    }

                    return FakeTransport::json($listing);
                }
            }

            return null;
        });
    }

    /** The account groups the credentials can see. */
    public static function accounts(string ...$names): HttpResponse
    {
        return FakeTransport::json(['accounts' => array_map(
            static fn (string $name): array => ['name' => $name, 'accountName' => 'Group of '.$name, 'type' => 'LOCATION_GROUP'],
            array_values($names),
        )]);
    }

    /**
     * The requests of one method to a path ending as given.
     *
     * @return list<array{method: string, url: string, headers: array<string, string>, body: ?string}>
     */
    public static function sent(FakeTransport $google, string $method, string $path): array
    {
        return array_values(array_filter(
            $google->apiRequests(),
            static fn (array $request): bool => $request['method'] === $method && str_ends_with((string) parse_url($request['url'], PHP_URL_PATH), $path),
        ));
    }
}
