<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\HttpClientTransport;

/**
 * The transport the add-on supplies, sending through a faked HTTP client.
 *
 * @command  vendor/bin/pest tests/Integration/Listings/HttpClientTransportTest.php
 */
covers(HttpClientTransport::class);

it('sends the request as given, with bounded waits and no redirects', function (): void {
    $sent = [];
    Http::fake(function (Request $request, array $options) use (&$sent) {
        $sent[] = [$request->method(), $request->url(), $request->header('Authorization'), $request->body(), $options['connect_timeout'], $options['timeout'], $options['allow_redirects']];

        return Http::response('{"made":true}', 201);
    });

    $response = app(HttpClientTransport::class)->send('POST', 'https://example.test/v1/things?x=1', ['Authorization' => 'Bearer t', 'Content-Type' => 'application/json'], '{"a":1}');

    expect([$response->status, $response->body])->toBe([201, '{"made":true}'])
        ->and($sent)->toBe([['POST', 'https://example.test/v1/things?x=1', ['Bearer t'], '{"a":1}', 5, 20, false]]);
});

it('sends no body where there is none, and hands a refusal back', function (): void {
    Http::fake(['*' => Http::response('no', 404)]);

    $response = app(HttpClientTransport::class)->send('GET', 'https://example.test/v1/things', [], null);

    expect([$response->status, $response->body])->toBe([404, 'no']);
    Http::assertSent(static fn (Request $request): bool => $request->body() === '');
});

it('reports a request never made as status 0, passing on nothing from the failure', function (): void {
    Http::fake(static fn (): never => throw new ConnectionException('cURL error 28 for https://example.test?key=do-not-repeat'));

    $response = app(HttpClientTransport::class)->send('GET', 'https://example.test', [], null);

    expect([$response->status, $response->body])->toBe([0, 'Could not connect to Google.']);
});

it('hands back a refusal that arrived before the transfer broke', function (): void {
    Http::fake(static fn (): never => throw new RequestException(new Response(new Psr7Response(500, [], 'cut sho'))));

    $response = app(HttpClientTransport::class)->send('GET', 'https://example.test', [], null);

    expect([$response->status, $response->body])->toBe([500, 'cut sho']);
});

it('is the transport where the site binds none', function (): void {
    expect(app(Transport::class))->toBeInstanceOf(HttpClientTransport::class);
});
