<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * One review Google listed for a listing in the sweep's removal pass.
 */
#[Unguarded]
#[Table(name: 'listings_review_sweep_seen')]
#[WithoutTimestamps]
final class ReviewSweepSeenRecord extends Model {}
