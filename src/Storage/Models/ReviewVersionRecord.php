<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * One stored version of a review.
 */
#[Unguarded]
#[Table(name: 'listings_review_versions')]
#[WithoutTimestamps]
final class ReviewVersionRecord extends Model {}
