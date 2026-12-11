<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Laravel;

use Exception;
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
}
