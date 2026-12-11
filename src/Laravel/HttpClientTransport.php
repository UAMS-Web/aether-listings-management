<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Laravel;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use SensitiveParameter;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;

/**
 * Sends the Business Profile client's requests through the application's HTTP client.
 *
 * The add-on binds it as the transport where the site binds none. A redirect is
 * not followed, so a signed request never goes to another address, and a
 * connection or a reply that takes too long counts as a request never made.
 */
final readonly class HttpClientTransport implements Transport
{
    public function __construct(private Factory $http) {}

    /**
     * @param  array<string, string>  $headers  Header name => value.
     */
    public function send(
        string $method,
        string $url,
        #[SensitiveParameter]
        array $headers,
        #[SensitiveParameter]
        ?string $body,
    ): HttpResponse {
        try {
            $response = $this->http->withHeaders($headers)
                ->connectTimeout(5)
                ->timeout(20)
                ->withoutRedirecting()
                ->send($method, $url, $body === null ? [] : ['body' => $body]);
        } catch (ConnectionException) {
            // The exception's own message can carry the URL, so it is not passed on
            return new HttpResponse(0, 'Could not connect to Google.');
        } catch (RequestException $exception) {
            // A transfer that broke after a refusal arrived: the refusal is still the answer
            $response = $exception->response;
        }

        return new HttpResponse($response->status(), $response->body());
    }
}
