<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * A review whose stored reply the last list read of an import did not return.
 */
#[Unguarded]
#[Table(name: 'listings_reply_misses')]
#[WithoutTimestamps]
final class ReplyMissRecord extends Model
{
    /**
     * Whether the table is there, which it is not until the site has migrated.
     */
    public static function kept(): bool
    {
        $record = new self;

        return $record->getConnection()->getSchemaBuilder()->hasTable($record->getTable());
    }
}
