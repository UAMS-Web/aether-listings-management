<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * The hash of a purged copy, which may not be stored again while there is a limit.
 */
#[Unguarded]
#[Table(name: 'listings_purged_copies', key: 'hash', keyType: 'string')]
#[WithoutIncrementing]
#[WithoutTimestamps]
final class PurgedCopyRecord extends Model {}
