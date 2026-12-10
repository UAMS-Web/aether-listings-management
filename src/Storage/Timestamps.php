<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * Times as the storage tables hold them: UTC, to the microsecond.
 */
final class Timestamps
{
    /**
     * A time as a column value, or null for no time.
     *
     * @param  ?DateTimeInterface  $time  Any time.
     */
    public static function column(?DateTimeInterface $time): ?string
    {
        if (! $time instanceof DateTimeInterface) {
            return null;
        }

        return DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * A column value as a time, or null when the column is empty.
     *
     * @param  mixed  $value  What the column holds.
     */
    public static function read(mixed $value): ?DateTimeImmutable
    {
        $text = Values::str($value);

        return $text === '' ? null : new DateTimeImmutable($text, new DateTimeZone('UTC'));
    }

    /**
     * The time at or before which a stored copy has been kept long enough.
     *
     * @param  DateTimeInterface  $now  The time the purge runs.
     * @param  int  $days  The most days a copy is kept.
     */
    public static function cutoff(DateTimeInterface $now, int $days): string
    {
        $cutoff = DateTimeImmutable::createFromInterface($now)->setTimezone(new DateTimeZone('UTC'))->modify("-{$days} days");

        return $cutoff->format('Y-m-d H:i:s.u');
    }
}
