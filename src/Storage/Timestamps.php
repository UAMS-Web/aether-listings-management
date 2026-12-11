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
    /** A thousand years: older than any stored copy, and still a date a column holds. */
    private const int MOST_DAYS = 365_000;

    /**
     * A time as a column value, or null for no time.
     *
     * @param  ?DateTimeInterface  $time  Any time.
     */
    public static function column(?DateTimeInterface $time): ?string
    {
        return $time instanceof DateTimeInterface ? self::text($time) : null;
    }

    /**
     * A time as text, as a column holds it.
     *
     * @param  DateTimeInterface  $time  Any time.
     */
    public static function text(DateTimeInterface $time): string
    {
        return DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * A column value as a time, or null when the column is empty.
     *
     * @param  mixed  $value  What the column holds.
     */
    public static function read(mixed $value): ?DateTimeImmutable
    {
        return Values::str($value) === '' ? null : self::parse($value);
    }

    /**
     * A column value as a time, for a column that always holds one.
     *
     * @param  mixed  $value  What the column holds.
     */
    public static function parse(mixed $value): DateTimeImmutable
    {
        return new DateTimeImmutable(Values::str($value), new DateTimeZone('UTC'));
    }

    /**
     * The time at or before which a stored copy has been kept long enough.
     *
     * @param  DateTimeInterface  $now  The time the purge runs.
     * @param  int  $days  The most days a copy is kept.
     */
    public static function cutoff(DateTimeInterface $now, int $days): string
    {
        $utc = DateTimeImmutable::createFromInterface($now)->setTimezone(new DateTimeZone('UTC'));

        // A count past the earliest date a column holds would wrap round to purge everything
        $days = min($days, self::MOST_DAYS);

        return self::text($utc->modify("-{$days} days"));
    }
}
