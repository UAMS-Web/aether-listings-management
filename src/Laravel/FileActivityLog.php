<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Laravel;

use Exception;
use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Action;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ActivityLog;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncStep;

/**
 * The activity log, in a file under storage.
 */
final readonly class FileActivityLog implements ActivityLog
{
    /** The most recent entries kept. */
    public const int RECENT = 300;

    /**
     * @param  list<string>  $secrets  Values that are never written, whatever a reason quotes.
     */
    public function __construct(private StateFile $file, private array $secrets) {}

    public function record(SyncStep $step, string $entryId): void
    {
        $code = $step->item->storeCode;

        try {
            $state = $this->file->read();

            if ($state === null) {
                Log::warning('Listing sync activity log could not be read, so it starts over.');
            }

            $recent = Values::arr($state['recent'] ?? null);
            $attention = Values::arr($state['attention'] ?? null);
            $action = $step->action();
            $entry = [
                'time' => now()->getTimestamp(),
                'store_code' => $code,
                'silo' => Values::str($step->item->silo),
                'mode' => $step->mode->value,
                'action' => $action->value,
                'reason' => str_replace($this->secrets, '[redacted]', $step->reason()),
                'entry' => $entryId,
            ];

            if ($action === Action::Review || $action === Action::Error) {
                // Newest first. One entry a store code, so the list is bounded by the listings
                unset($attention[$code]);
                $attention = [$code => $entry] + $attention;
            } elseif ($step->outcome?->isSettled() === true) {
                unset($attention[$code]);
            }

            // The times behind the dashboard's counts, which the cap on recent entries must not cut short
            $times = Values::arr($state['times'] ?? null);

            // A listing that already matched is not worth a line
            if ($action !== Action::Noop) {
                $recent = array_slice([$entry, ...$recent], 0, self::RECENT);
                $times[$action->value] = [...Values::arr($times[$action->value] ?? null), $entry['time']];
            }

            $aDayAgo = $entry['time'] - 86400;
            $times = array_map(static fn (mixed $list): array => self::after(Values::arr($list), $aDayAgo), $times);

            $this->file->write(['recent' => $recent, 'attention' => $attention, 'times' => $times]);
        } catch (Exception $exception) {
            // The sync has done its work: a full disk must not fail the job
            Log::error('Listing sync activity could not be logged.', ['entry' => $entryId, 'store_code' => $code, 'error' => $exception->getMessage()]);
        }
    }

    public function counts(int $since): array
    {
        $counts = [];

        foreach (Values::arr($this->file->read()['times'] ?? null) as $action => $times) {
            // The keys are action names; the cast says so to the analyzer and changes nothing
            // @pest-mutate-ignore: RemoveStringCast
            $counts[(string) $action] = \count(self::after(Values::arr($times), $since));
        }

        return $counts;
    }

    public function readable(): bool
    {
        return $this->file->read() !== null;
    }

    public function recent(): array
    {
        return $this->entries('recent');
    }

    public function attention(): array
    {
        return $this->entries('attention');
    }

    /**
     * @param  array<array-key, mixed>  $times  Unix times.
     * @return array<array-key, mixed> The times after one.
     */
    private static function after(array $times, int $since): array
    {
        return array_filter($times, static fn (mixed $time): bool => $time > $since);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function entries(string $list): array
    {
        return array_values(array_map(Values::arr(...), Values::arr($this->file->read()[$list] ?? null)));
    }
}
