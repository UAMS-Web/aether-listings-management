<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * One location's figure for one metric on one day.
 */
#[Unguarded]
#[Table(name: 'listings_daily_metrics')]
#[WithoutTimestamps]
final class DailyMetricRecord extends Model {}
