<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Performance;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * The range and filters a person chose on the statistics dashboard or its export.
 */
final readonly class PerformanceQuery
{
    /** The longest range allowed, in days, so one request cannot read the whole table. */
    public const int MOST_DAYS = 731;

    /** The days a range covers when none is chosen. */
    public const int DEFAULT_DAYS = 28;

    /**
     * @param  string  $from  The first day, `YYYY-MM-DD`.
     * @param  string  $to  The last day, `YYYY-MM-DD`.
     * @param  bool  $compare  Whether to compare with the period of the same length before it.
     * @param  string  $clinic  A location entry id, or empty for every clinic.
     * @param  string  $provider  A provider entry id, or empty for every provider.
     * @param  string  $serviceLine  A service line name, `PerformanceReport::NO_LINE`, or empty for every one.
     * @param  string  $type  `location`, `provider`, or empty for both.
     * @param  string  $owner  An owner, as `ListingInfo::$owner` names it, or empty for every owner the user may see.
     */
    public function __construct(
        public string $from,
        public string $to,
        // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
        // tests that omit the argument read the default.
        // @pest-mutate-ignore: TrueToFalse
        public bool $compare = true,
        public string $clinic = '',
        public string $provider = '',
        public string $serviceLine = '',
        public string $type = '',
        public string $owner = '',
    ) {}

    /**
     * Read the choices from a request, replacing anything unusable with the default.
     *
     * @param  Request  $request  The request.
     * @param  DateTimeImmutable  $today  The current time.
     */
    public static function fromRequest(Request $request, DateTimeImmutable $today): self
    {
        $utc = new DateTimeZone('UTC');
        $last = $today->setTimezone($utc)->modify('-'.PerformanceReport::LAG_DAYS.' days');
        $to = self::day($request->query('to')) ?? $last->format('Y-m-d');
        $from = self::day($request->query('from')) ?? new DateTimeImmutable($to, $utc)->modify('-'.(self::DEFAULT_DAYS - 1).' days')->format('Y-m-d');

        [$from, $to] = [min($from, $to), max($from, $to)];

        // A longer range is cut to its latest days
        $earliest = new DateTimeImmutable($to, $utc)->modify('-'.(self::MOST_DAYS - 1).' days')->format('Y-m-d');
        $from = max($from, $earliest);
        $type = Values::str($request->query('type'));

        return new self(
            $from,
            $to,
            $request->query('compare', '1') !== '0',
            Values::str($request->query('clinic')),
            Values::str($request->query('provider')),
            Values::str($request->query('service_line')),
            in_array($type, ['location', 'provider'], true) ? $type : '',
            Values::str($request->query('owner')),
        );
    }

    /**
     * The first day of the period of the same length before this one.
     */
    public function previousFrom(): string
    {
        return new DateTimeImmutable($this->from, new DateTimeZone('UTC'))->modify('-'.$this->length().' days')->format('Y-m-d');
    }

    /**
     * The last day of the period of the same length before this one.
     */
    public function previousTo(): string
    {
        return new DateTimeImmutable($this->from, new DateTimeZone('UTC'))->modify('-1 day')->format('Y-m-d');
    }

    /**
     * Whether the choices keep a listing.
     */
    public function keeps(ListingInfo $listing): bool
    {
        return ($this->owner === '' || $listing->owner === $this->owner)
            && ($this->clinic === '' || $listing->locationEntryId === $this->clinic)
            && ($this->provider === '' || $listing->providerEntryId === $this->provider)
            && ($this->type === '' || $listing->isProvider() === ($this->type === 'provider'))
            && ($this->serviceLine === '' || ($this->serviceLine === PerformanceReport::NO_LINE ? $listing->serviceLines === [] : in_array($this->serviceLine, $listing->serviceLines, true)));
    }

    /**
     * The choices as the query string the page and the export share.
     *
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        return array_filter([
            'from' => $this->from,
            'to' => $this->to,
            'compare' => $this->compare ? '1' : '0',
            'clinic' => $this->clinic,
            'provider' => $this->provider,
            'service_line' => $this->serviceLine,
            'type' => $this->type,
            'owner' => $this->owner,
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * How many days the range covers.
     */
    private function length(): int
    {
        return count(PerformanceReport::days($this->from, $this->to));
    }

    /**
     * A `YYYY-MM-DD` day from a request value, or null where it is not a real one.
     */
    private static function day(mixed $value): ?string
    {
        $text = Values::str($value);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $text, new DateTimeZone('UTC'));

        return $day !== false && $day->format('Y-m-d') === $text ? $text : null;
    }
}
