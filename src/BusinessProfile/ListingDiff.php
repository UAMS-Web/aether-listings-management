<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

use DateTimeImmutable;

/**
 * Which of a listing's fields and attributes differ from what the content says.
 *
 * Values are compared after normalization (phone digits only, white space in a
 * title or description collapsed, categories by resource name in any order, hours as periods in
 * any order, special hours from today on), so a formatting difference is not a
 * change. Only the fields the sync owns are ever compared or written; photos,
 * posts and questions belong to people.
 */
final class ListingDiff
{
    /** The Business Profile fields the sync owns, in the order an update mask names them. */
    public const array OWNED_FIELDS = ['title', 'storefrontAddress', 'serviceArea', 'latlng', 'phoneNumbers', 'websiteUri', 'categories', 'profile', 'regularHours', 'specialHours'];

    /**
     * Owned fields a create sends and an update never does.
     *
     * Google refuses a `latlng` update on a listing whose pin it manages
     * (`LAT_LNG_UPDATES_NOT_PERMITTED`), and one refused field fails the whole
     * patch, so an existing listing's pin is left to Google.
     */
    public const array CREATE_ONLY_FIELDS = ['latlng'];

    /**
     * The desired fields that differ from the live listing.
     *
     * A field in self::CREATE_ONLY_FIELDS is never reported: an update does not
     * send it. A field the content does not state is never compared, so the sync cannot
     * clear it. Special hours the content states as none are compared, and clear
     * the listing's: an empty set is a statement.
     *
     * @param  array<string, mixed>  $desired  Fields from the field mapper.
     * @param  array<array-key, mixed>  $live  The live listing as the API returns it.
     * @param  string  $today  Today, `YYYY-MM-DD`; special hours before it are not compared.
     * @return array<string, mixed> The subset of $desired that differs; empty when nothing needs writing.
     */
    public static function changedFields(array $desired, array $live, string $today = ''): array
    {
        $changed = [];

        foreach (array_diff(self::OWNED_FIELDS, self::CREATE_ONLY_FIELDS) as $field) {
            // Skip a field the content does not state
            if (! array_key_exists($field, $desired)) {
                continue;
            }

            if (self::normalize($field, $desired[$field], $today) !== self::normalize($field, $live[$field] ?? null, $today)) {
                $changed[$field] = $desired[$field];
            }
        }

        return $changed;
    }

    /**
     * The `updateMask` for a set of changed fields, naming only fields the sync owns.
     *
     * @param  array<string, mixed>  $changed  Fields from self::changedFields().
     * @return string Comma-separated field names.
     */
    public static function updateMask(array $changed): string
    {
        return implode(',', array_intersect(self::OWNED_FIELDS, array_keys($changed)));
    }

    /**
     * The desired attributes that are missing from the listing or hold another value.
     *
     * @param  array<string, bool>  $desired  Attribute name => value, from the field mapper.
     * @param  array<string, bool>  $live  From Client::attributes().
     * @return array<string, bool>
     */
    public static function changedAttributes(array $desired, array $live): array
    {
        return array_filter(
            $desired,
            static fn (bool $value, string $name): bool => ! array_key_exists($name, $live) || $live[$name] !== $value,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * A field value in a form that compares equal across harmless formatting differences.
     *
     * @param  string  $field  A field name from self::OWNED_FIELDS.
     * @param  mixed  $value  The value, or null when the listing has none.
     * @param  string  $today  Today, `YYYY-MM-DD`, for special hours.
     * @return mixed The comparable form, or null when there is no value.
     */
    private static function normalize(string $field, mixed $value, string $today): mixed
    {
        // No special hours and an empty set are the same statement
        if ($field === 'specialHours') {
            return self::normalizeSpecialHours(Values::arr($value), $today);
        }

        if ($value === null) {
            return null;
        }

        // An empty address is the statement that a listing has none, the same as a listing with none
        if ($field === 'storefrontAddress' && $value === []) {
            return null;
        }

        $parts = Values::arr($value);

        return match ($field) {
            'serviceArea' => self::normalizeServiceArea($parts),
            'title' => is_string($value) ? self::collapseWhitespace($value) : $value,
            'phoneNumbers' => ['primaryPhone' => self::normalizePhone(Values::str($parts['primaryPhone'] ?? null))],
            // The parts the content states, trimmed; the region and language codes are Google's defaults
            'storefrontAddress' => [
                'postalCode' => trim(Values::str($parts['postalCode'] ?? null)),
                'administrativeArea' => trim(Values::str($parts['administrativeArea'] ?? null)),
                'locality' => trim(Values::str($parts['locality'] ?? null)),
                'addressLines' => array_map(static fn (mixed $line): string => trim(Values::str($line)), Values::arr($parts['addressLines'] ?? null)),
            ],
            'categories' => self::normalizeCategories($parts),
            'profile' => ['description' => self::collapseWhitespace(Values::str($parts['description'] ?? null))],
            'regularHours' => self::normalizeHours($parts),
            default => is_string($value) ? trim($value) : $value,
        };
    }

    /**
     * A service area as its business type and its places, each a place ID and a name, in a fixed order.
     *
     * The region code is needed to write a service area and is not compared, so
     * a listing Google returns without one is not a change.
     *
     * @param  array<array-key, mixed>  $area  A `serviceArea` field.
     * @return array{businessType: string, places: list<array{string, string}>}
     */
    private static function normalizeServiceArea(array $area): array
    {
        $places = [];

        foreach (Values::arr(Values::arr($area['places'] ?? null)['placeInfos'] ?? null) as $info) {
            $info = Values::arr($info);
            $places[] = [trim(Values::str($info['placeId'] ?? null)), trim(Values::str($info['placeName'] ?? null))];
        }

        sort($places);

        return ['businessType' => trim(Values::str($area['businessType'] ?? null)), 'places' => $places];
    }

    /**
     * Text with every run of white space reduced to one plain space, and its ends trimmed.
     *
     * Google stores a title or description with its white space collapsed, so a
     * non-breaking space, a double space or a tab in the content never equals
     * what the listing returns. White space is the ASCII set plus the Unicode
     * separators (`\p{Z}`), in any mix. A zero-width space is not white space to
     * the expression and is left alone.
     *
     * @param  string  $text  A title or description.
     */
    private static function collapseWhitespace(string $text): string
    {
        $collapsed = preg_replace('/[\s\p{Z}]+/u', ' ', $text);

        // Text that is not valid UTF-8 cannot be matched as Unicode; collapse the ASCII white space only
        $collapsed ??= preg_replace('/\s+/', ' ', $text) ?? $text;

        return trim($collapsed);
    }

    /**
     * A phone number as its digits, without the United States country code.
     *
     * The content stores a number as `+15016868149` and Google returns it as
     * `(501) 686-8149`; both are `5016868149` here, so neither counts as a change.
     *
     * @param  string  $phone  A phone number in any format.
     */
    public static function normalizePhone(string $phone): string
    {
        $digits = implode('', array_filter(str_split($phone), ctype_digit(...)));

        return strlen($digits) === 11 && $digits[0] === '1' ? substr($digits, 1) : $digits;
    }

    /**
     * Regular hours as the open day, open time, close day and close time of each period, sorted.
     *
     * Google may give midnight as `{}` and leave out a zero part, and a period
     * that closes at midnight may close at 24:00 or at 00:00 the next day; each
     * pair reads the same here.
     *
     * @param  array<array-key, mixed>  $hours  A `regularHours` field.
     * @return list<array{string, array{int, int}, string, array{int, int}}>
     */
    private static function normalizeHours(array $hours): array
    {
        $days = array_values(RegularHours::DAYS);
        $next = array_combine($days, [...array_slice($days, 1), $days[0]]);
        $periods = [];

        foreach (Values::arrays($hours['periods'] ?? null) as $period) {
            $openDay = Values::str($period['openDay'] ?? null);
            $closeDay = Values::str($period['closeDay'] ?? null);
            $close = self::clock($period['closeTime'] ?? null);

            // Midnight starting the next day is 24:00 ending this one
            if ($close === [0, 0] && $closeDay === ($next[$openDay] ?? null)) {
                $closeDay = $openDay;
                $close = [24, 0];
            }

            $periods[] = [$openDay, self::clock($period['openTime'] ?? null), $closeDay, $close];
        }

        sort($periods);

        return $periods;
    }

    /**
     * Special hours from today on, as each period's date alone when it is closed, or its date, times and end date when open, sorted.
     *
     * A period with no end date ends on its start date, and a closed period's
     * times are ignored, as Business Profile reads them.
     *
     * @param  array<array-key, mixed>  $hours  A `specialHours` field, or empty.
     * @param  string  $today  Today, `YYYY-MM-DD`; an earlier period is left out.
     * @return list<list<mixed>>
     */
    private static function normalizeSpecialHours(array $hours, string $today): array
    {
        $periods = [];

        foreach (Values::arrays($hours['specialHourPeriods'] ?? null) as $period) {
            $start = self::dateText($period['startDate'] ?? null);

            if ($start < $today) {
                continue;
            }

            if (($period['closed'] ?? false) === true) {
                $periods[] = [$start];

                continue;
            }

            $end = self::dateText($period['endDate'] ?? $period['startDate'] ?? null);
            $close = self::clock($period['closeTime'] ?? null);

            // Midnight starting the next day is 24:00 ending this one
            if ($close === [0, 0] && $end === new DateTimeImmutable($start)->modify('+1 day')->format('Y-m-d')) {
                $end = $start;
                $close = [24, 0];
            }

            $periods[] = [$start, self::clock($period['openTime'] ?? null), $end, $close];
        }

        sort($periods);

        return $periods;
    }

    /**
     * The dates from today on where the listing has special hours the content does not, which a write would replace.
     *
     * @param  array<string, mixed>  $desired  Fields from the field mapper.
     * @param  array<array-key, mixed>  $live  The live listing.
     * @param  string  $today  Today, `YYYY-MM-DD`.
     * @return list<string> `YYYY-MM-DD` dates, in order; empty when the content does not state special hours.
     */
    public static function replacedSpecialDates(array $desired, array $live, string $today): array
    {
        if (! array_key_exists('specialHours', $desired)) {
            return [];
        }

        $kept = self::normalizeSpecialHours(Values::arr($desired['specialHours']), $today);
        $dates = [];

        foreach (self::normalizeSpecialHours(Values::arr($live['specialHours'] ?? null), $today) as $period) {
            if (! in_array($period, $kept, true)) {
                $dates[] = Values::str($period[0]);
            }
        }

        return array_values(array_unique($dates));
    }

    /**
     * A Business Profile date as `YYYY-MM-DD`; a missing part is zero.
     *
     * @param  mixed  $date  A date: `year`, `month` and `day`.
     */
    private static function dateText(mixed $date): string
    {
        $date = Values::arr($date);

        return sprintf('%04d-%02d-%02d', Values::str($date['year'] ?? null), Values::str($date['month'] ?? null), Values::str($date['day'] ?? null));
    }

    /**
     * A Business Profile time of day as its hours and minutes; a missing part is zero.
     *
     * @param  mixed  $time  A time of day: `hours` and `minutes`.
     * @return array{int, int}
     */
    private static function clock(mixed $time): array
    {
        $time = Values::arr($time);

        return [(int) Values::str($time['hours'] ?? null), (int) Values::str($time['minutes'] ?? null)];
    }

    /**
     * Categories by resource name, the additional ones in a fixed order.
     *
     * @param  array<array-key, mixed>  $categories  A `categories` field.
     * @return array{primary: string, additional: list<string>}
     */
    private static function normalizeCategories(array $categories): array
    {
        $additional = array_map(
            static fn (array $category): string => Values::str($category['name'] ?? null),
            Values::arrays($categories['additionalCategories'] ?? null),
        );
        sort($additional);

        return [
            'primary' => Values::str(Values::arr($categories['primaryCategory'] ?? null)['name'] ?? null),
            'additional' => $additional,
        ];
    }
}
