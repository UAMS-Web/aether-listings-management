<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * Where one listing's daily metrics are read to.
 */
#[Unguarded]
#[Table(name: 'listings_metric_syncs')]
#[WithoutTimestamps]
final class MetricSyncRecord extends Model {}
