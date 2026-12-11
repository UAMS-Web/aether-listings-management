<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReadBudget;

/**
 * What the gateway tests share: a client on a fake transport, and a budget that
 * records its pauses instead of sleeping.
 */
final class Gateways
{
    /** @var list<int> The seconds each pause asked for. */
    public array $waits = [];

    public function client(FakeTransport $transport): Client
    {
        return new Client(new Credentials('client-id', 'client-secret', 'refresh-token'), $transport);
    }

    public function budget(): ReadBudget
    {
        return new ReadBudget(clock: static fn (): int => 1_000_000, wait: function (int $seconds): void {
            $this->waits[] = $seconds;
        });
    }

    /**
     * A transport answering each API request with the next of these, the last one for good.
     *
     * @param  HttpResponse  ...$responses  The answers, in order.
     */
    public static function answering(HttpResponse ...$responses): FakeTransport
    {
        return new FakeTransport(function (string $method, string $url) use (&$responses): ?HttpResponse {
            if (str_contains($url, 'oauth2')) {
                return null;
            }

            return count($responses) > 1 ? array_shift($responses) : $responses[0];
        });
    }
}
