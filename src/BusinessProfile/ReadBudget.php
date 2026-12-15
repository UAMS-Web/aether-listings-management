<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

use Closure;

/**
 * The pace of one API's reads, and the backoff after Google asks to slow down.
 *
 * Reads are kept under a number per minute. A read refused for a while (429, 500,
 * 502, 503 or 504) is tried again after each pause in self::BACKOFF, and a
 * refusal for the whole day is not retried. Nothing here counts against or pauses
 * CreateQuota, so a long review import leaves the daily creates alone. Google
 * grants each API its own quota, so share one budget per API.
 */
final class ReadBudget
{
    /** The reads a minute Google grants an API by default. */
    public const int PER_MINUTE = 300;

    /** The seconds to wait before each further try of a refused read. */
    public const array BACKOFF = [5, 15, 40];

    /** @var list<int> When each read of the last minute was sent, oldest first. */
    private array $sent = [];

    /** @var Closure(): int The current Unix time. */
    private readonly Closure $clock;

    /** @var Closure(int): mixed Waits a number of seconds. */
    private readonly Closure $wait;

    /**
     * @param  int  $perMinute  The most reads sent in any 60 seconds; at least one.
     * @param  ?Closure(): int  $clock  The current Unix time; the system clock when null.
     * @param  ?Closure(int): mixed  $wait  Waits the given seconds; sleeps when null.
     */
    public function __construct(private readonly int $perMinute = self::PER_MINUTE, ?Closure $clock = null, ?Closure $wait = null)
    {
        $this->clock = $clock ?? time(...);

        // Without the injected pause every retry test sleeps for real, and the run times out instead of failing
        // @pest-mutate-ignore: CoalesceRemoveLeft
        $this->wait = $wait ?? sleep(...);
    }

    /**
     * Make one read within the budget, retrying it while Google asks to slow down.
     *
     * @param  Closure(): array<array-key, mixed>  $call  Sends the request.
     * @param  ?int  $maxWait  The most seconds to spend waiting, for the pace and for each pause before a retry together; null for no bound.
     * @return array<array-key, mixed>
     *
     * @throws RateLimitedException When the day's quota is used up, the last retry is refused too, or the next wait would pass $maxWait.
     * @throws ApiException When the read itself fails for any other reason.
     */
    public function read(Closure $call, ?int $maxWait = null): array
    {
        $attempt = 0;
        $waited = 0;

        while (true) {
            $waited += $this->take($maxWait === null ? null : $maxWait - $waited);

            try {
                return $call();
            } catch (RateLimitedException $rateLimitedException) {
                $pause = self::BACKOFF[$attempt++] ?? null;

                if ($rateLimitedException->daily || $pause === null || ($maxWait !== null && $waited + $pause > $maxWait)) {
                    throw $rateLimitedException;
                }

                ($this->wait)($pause);
                $waited += $pause;
            }
        }
    }

    /**
     * Take a place in the last minute's reads, waiting for the oldest to age out when it is full.
     *
     * @param  ?int  $allowed  The most seconds this may wait; null for no bound.
     * @return int The seconds waited.
     *
     * @throws RateLimitedException When the wait would pass $allowed, so nothing is sent.
     */
    private function take(?int $allowed): int
    {
        $now = ($this->clock)();
        $this->sent = array_values(array_filter($this->sent, static fn (int $at): bool => $at > $now - 60));
        $waited = 0;

        if (count($this->sent) >= max(1, $this->perMinute)) {
            $waited = $this->sent[0] + 60 - $now;

            if ($allowed !== null && $waited > $allowed) {
                throw new RateLimitedException('The read waits '.$waited." seconds for the minute's reads to age out, more than the ".$allowed.' allowed.', refused: false);
            }

            ($this->wait)($waited);
            $now = ($this->clock)();
        }

        $this->sent[] = $now;

        return $waited;
    }
}
