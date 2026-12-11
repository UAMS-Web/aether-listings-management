<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Laravel;

use Closure;
use Exception;
use Illuminate\Filesystem\LockableFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * One JSON file of the add-on's own state, replaced whole so a reader never sees half of it.
 */
final readonly class StateFile
{
    public function __construct(private string $path) {}

    /**
     * Never throws: an entry save reads the modes, and must not fail over them.
     *
     * @return ?array<array-key, mixed> The data, empty with no file yet, or null where it cannot be read.
     */
    public function read(): ?array
    {
        if (! File::exists($this->path)) {
            return [];
        }

        try {
            $data = json_decode(File::get($this->path), true);
        } catch (Exception $exception) {
            Log::warning('Listing sync state file could not be opened.', ['path' => $this->path, 'error' => $exception->getMessage()]);

            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * @param  array<array-key, mixed>  $data  What the file is to hold.
     */
    public function write(array $data): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        File::ensureDirectoryExists(dirname($this->path));
        File::replace($this->path, $json);
    }

    /**
     * Hold a lock across the read and write. Use a separate file because the data file itself is replaced.
     *
     * @param  Closure(?array<array-key, mixed>): array<array-key, mixed>  $change
     */
    public function update(Closure $change): void
    {
        $lock = new LockableFile(sprintf('%s.lock', $this->path), 'c');

        try {
            $lock->getExclusiveLock(true);
            $this->write($change($this->read()));
        } finally {
            // The handle closes, and the lock goes with it, as this method returns either way
            // @pest-mutate-ignore: RemoveMethodCall
            $lock->close();
        }
    }
}
