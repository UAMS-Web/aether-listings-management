<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * One listing of the daily review sweep.
 */
#[Unguarded]
#[Table(name: 'listings_review_sweeps')]
#[WithoutTimestamps]
final class ReviewSweepRecord extends Model {}
