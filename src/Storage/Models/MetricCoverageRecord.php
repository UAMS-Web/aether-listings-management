<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * One listing's day for which Google answered every metric.
 */
#[Unguarded]
#[Table(name: 'listings_metric_coverage')]
#[WithoutTimestamps]
final class MetricCoverageRecord extends Model {}
