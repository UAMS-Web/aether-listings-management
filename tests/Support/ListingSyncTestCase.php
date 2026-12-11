<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\InMemoryCreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\TestCase;

/** Create real Statamic entries in a private store and route Google requests through test doubles. */
abstract class ListingSyncTestCase extends TestCase
{
    private string $entryDirectory;

    /** @param Application $app The test application. */
    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $this->entryDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'listings-sync-'.Str::uuid();
        $app['config']->set('cache.default', 'array');
        foreach (['collections', 'entries', 'collection-trees'] as $store) {
            $app['config']->set("statamic.stache.stores.{$store}.directory", $this->entryDirectory.'/'.$store);
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        app()->instance(CreateQuotaStore::class, new InMemoryCreateQuotaStore);
        app()->singleton(Client::class, static fn (): Client => new Client(new Credentials('test-id', 'test-secret', 'test-refresh'), new class implements Transport
        {
            /** @param array<string, string> $headers Request headers. */
            public function send(string $method, string $url, array $headers, ?string $body): HttpResponse
            {
                $response = Http::withHeaders($headers)->send($method, $url, $body === null ? [] : ['body' => $body]);

                return new HttpResponse($response->status(), $response->body());
            }
        }));
    }

    #[\Override]
    protected function tearDown(): void
    {
        File::deleteDirectory($this->entryDirectory);

        parent::tearDown();
    }
}
