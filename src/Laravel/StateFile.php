<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Laravel;

use Illuminate\Support\Facades\File;

/**
 * One JSON file of the add-on's own state, replaced whole so a reader never sees half of it.
 */
final readonly class StateFile
{
    public function __construct(private string $path) {}

    /**
     * @return ?array<array-key, mixed> The data, empty with no file yet, or null where the file does not hold it.
     */
    public function read(): ?array
    {
        if (! File::exists($this->path)) {
            return [];
        }

        $data = json_decode(File::get($this->path), true);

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
