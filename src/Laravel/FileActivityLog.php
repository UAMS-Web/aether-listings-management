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

    /** The most listings held for a person at once. */
    public const int ATTENTION = 1000;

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
                unset($attention[$code]);
                $attention = array_slice([$code => $entry] + $attention, 0, self::ATTENTION, true);
            } elseif ($step->outcome?->isSettled() === true) {
                unset($attention[$code]);
            }

            // A listing that already matched is not worth a line
            if ($action !== Action::Noop) {
                $recent = array_slice([$entry, ...array_values($recent)], 0, self::RECENT);
            }

            $this->file->write(['recent' => $recent, 'attention' => $attention]);
        } catch (Exception $exception) {
            // The sync has done its work: a full disk must not fail the job
            Log::error('Listing sync activity could not be logged.', ['entry' => $entryId, 'store_code' => $code, 'error' => $exception->getMessage()]);
        }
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
     * @return list<array<array-key, mixed>>
     */
    private function entries(string $list): array
    {
        return array_values(array_map(Values::arr(...), Values::arr($this->file->read()[$list] ?? null)));
    }
}
