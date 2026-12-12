<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Laravel;

use RuntimeException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\OrphanRecords;

/**
 * The orphan records, in a file under storage.
 */
final readonly class FileOrphanRecords implements OrphanRecords
{
    public function __construct(private StateFile $file) {}

    public function listings(): array
    {
        /** @var array<string, array{kind: string, silo: ?string, location: string, provider: ?string, slugs: list<string>}> */
        return Values::arr($this->read()['listings'] ?? null);
    }

    public function remember(array $rows): void
    {
        $this->change(static fn (array $state): array => ['listings' => array_replace(Values::arr($state['listings'] ?? null), $rows)] + $state);
    }

    public function orphans(): array
    {
        /** @var array<string, array{cause: string, since: int, closed: ?int}> */
        return Values::arr($this->read()['orphans'] ?? null);
    }

    public function record(array $orphans): void
    {
        $this->change(static fn (array $state): array => ['orphans' => $orphans] + $state);
    }

    public function forget(string $storeCode): void
    {
        $this->change(static function (array $state) use ($storeCode): array {
            $listings = Values::arr($state['listings'] ?? null);
            $orphans = Values::arr($state['orphans'] ?? null);
            unset($listings[$storeCode], $orphans[$storeCode]);

            return ['listings' => $listings, 'orphans' => $orphans];
        });
    }

    public function readable(): bool
    {
        return $this->file->read() !== null;
    }

    /** @return array<array-key, mixed> */
    private function read(): array
    {
        return $this->file->read() ?? throw new RuntimeException('The orphan records could not be read.');
    }

    /**
     * @param  callable(array<array-key, mixed>): array<array-key, mixed>  $change
     */
    private function change(callable $change): void
    {
        $this->file->update(static fn (?array $state): array => $change($state ?? throw new RuntimeException('The orphan records could not be read.')));
    }
}
