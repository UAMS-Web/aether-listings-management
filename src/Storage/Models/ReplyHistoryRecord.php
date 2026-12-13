<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * One step a reply took.
 */
#[Unguarded]
#[Table(name: 'listings_reply_history')]
#[WithoutTimestamps]
final class ReplyHistoryRecord extends Model {}
