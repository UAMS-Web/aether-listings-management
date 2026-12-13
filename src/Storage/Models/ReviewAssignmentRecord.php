<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * Who a review and its reply's approval are assigned to.
 */
#[Unguarded]
#[Table(name: 'listings_review_assignments')]
#[WithoutTimestamps]
final class ReviewAssignmentRecord extends Model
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
