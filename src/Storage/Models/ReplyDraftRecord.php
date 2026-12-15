<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * The reply being written and approved for one review.
 */
#[Unguarded]
#[Table(name: 'listings_reply_drafts')]
#[WithoutTimestamps]
final class ReplyDraftRecord extends Model
{
    /**
     * Whether the table is there. A site that switched reviews off before upgrading never ran its
     * migration, and still has its stored reviews purged.
     */
    public static function kept(): bool
    {
        $record = new self;

        return $record->getConnection()->getSchemaBuilder()->hasTable($record->getTable());
    }
}
