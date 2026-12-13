<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * One reusable reply template.
 *
 * @property int $id
 */
#[Unguarded]
#[Table(name: 'listings_reply_templates')]
#[WithoutTimestamps]
final class ReplyTemplateRecord extends Model {}
