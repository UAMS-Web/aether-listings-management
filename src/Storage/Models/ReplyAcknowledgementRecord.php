<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * One acknowledgement of the reply guardrail, made before a reply was sent.
 */
#[Unguarded]
#[Table(name: 'listings_reply_acknowledgements')]
#[WithoutTimestamps]
final class ReplyAcknowledgementRecord extends Model {}
