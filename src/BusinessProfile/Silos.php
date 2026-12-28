<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * The silos and their modes, as configuration.
 *
 * A silo is one brand's pair of Google account groups, one for provider listings
 * and one for location listings, and it is the only writer to those two groups.
 * Each silo runs off, as a dry run or live, and a live silo runs as a dry run
 * anywhere but the production host. A brand with no silo is never synced.
 */
final readonly class Silos
{
    /** The brand a listing title leads with when its silo names none. */
    public const string DEFAULT_TITLE_BRAND = 'UAMS Health';

    /**
     * @param  array<array-key, array{brand: ?string, title_brand?: string, location_prefix?: ?string, accounts: array{provider: string, location: string}}>  $silos  Silo name (an integer key when the name is numeric) => the brand it serves (null for the default brand), the brand its provider titles lead with, the prefix its location titles take (null for the default, empty for none) and its two account groups.
     * @param  array<array-key, string>  $modes  Silo name => configured mode; a silo with none is off.
     * @param  bool  $isProduction  Whether this is the production host.
     * @param  string  $notProduction  Why it is not, as `ProductionCheck` words it; empty on production, and for a dry run that was asked for.
     */
    public function __construct(
        public array $silos,
        public array $modes,
        public bool $isProduction,
        public string $notProduction = '',
    ) {}

    /**
     * Read the silos from the add-on's configuration, dropping anything malformed.
     *
     * A silo without both account groups is kept with an empty group, so the sync
     * reports the missing group instead of acting as if the silo did not exist.
     *
     * @param  mixed  $silos  The `silos` setting.
     * @param  mixed  $modes  The `modes` setting.
     * @param  bool  $isProduction  Whether this is the production host.
     */
    public static function fromConfig(mixed $silos, mixed $modes, bool $isProduction): self
    {
        $parsed = [];

        foreach (Values::arr($silos) as $name => $silo) {
            $silo = Values::arr($silo);
            $accounts = Values::arr($silo['accounts'] ?? null);
            $brand = Values::str($silo['brand'] ?? null);

            // A location prefix that is set and empty means none; one that is not set means the default
            $prefix = $silo['location_prefix'] ?? null;

            $parsed[$name] = [
                'brand' => $brand === '' ? null : $brand,
                'title_brand' => trim(Values::str($silo['title_brand'] ?? null)),
                'location_prefix' => $prefix === null ? null : trim(Values::str($prefix)),
                'accounts' => [
                    'provider' => Values::str($accounts['provider'] ?? null),
                    'location' => Values::str($accounts['location'] ?? null),
                ],
            ];
        }

        $parsedModes = [];
        foreach (Values::arr($modes) as $name => $mode) {
            $parsedModes[$name] = Values::str($mode);
        }

        return new self($parsed, $parsedModes, $isProduction);
    }

    /**
     * The silo that serves a brand: the silo for that brand, or for no brand the default silo.
     *
     * @param  ?string  $brand  The brand a location carries, or null (or empty) for the default brand.
     * @return ?string The silo name, or null when the brand has no silo.
     */
    public function forBrand(?string $brand): ?string
    {
        $brand = $brand === '' ? null : $brand;

        foreach ($this->silos as $name => $silo) {
            if ($silo['brand'] === $brand) {
                // A numeric silo name is an integer key; the caller is promised a string
                return (string) $name;
            }
        }

        return null;
    }

    /**
     * The brand a silo's provider listing titles lead with.
     *
     * @param  ?string  $silo  The silo name, or null for a location with no silo.
     * @return string The silo's `title_brand`, or `UAMS Health` when it has none, it is blank or the silo is unknown.
     */
    public function titleBrand(?string $silo): string
    {
        $brand = $silo === null ? '' : ($this->silos[$silo]['title_brand'] ?? '');

        return $brand === '' ? self::DEFAULT_TITLE_BRAND : $brand;
    }

    /**
     * The prefix a location's own listing title takes when the location asks for one.
     *
     * A silo whose `location_prefix` is set and empty never prefixes a location.
     *
     * @param  ?string  $silo  The silo name, or null for a location with no silo.
     * @return string The silo's `location_prefix`, which may be empty; `UAMS Health` for an unknown silo, none, or a silo that does not set one.
     */
    public function locationPrefix(?string $silo): string
    {
        return $silo === null ? self::DEFAULT_TITLE_BRAND : ($this->silos[$silo]['location_prefix'] ?? self::DEFAULT_TITLE_BRAND);
    }

    /**
     * Whether a silo is configured.
     *
     * @param  string  $silo  A silo name.
     */
    public function has(string $silo): bool
    {
        return isset($this->silos[$silo]);
    }

    /**
     * The mode a silo actually runs in.
     *
     * @param  string  $silo  A silo name.
     */
    public function mode(string $silo): Mode
    {
        return Mode::effective($this->modes[$silo] ?? null, $this->isProduction);
    }

    /**
     * Why a silo set to live runs as a dry run here, in parentheses to end an outcome's reason with.
     *
     * @param  ?string  $silo  The silo name, or null for a location with no silo.
     * @return string Empty where the silo runs in the mode it is set to.
     */
    public function capNote(?string $silo): string
    {
        return $silo !== null && $this->notProduction !== '' && ($this->modes[$silo] ?? null) === Mode::Live->value
            ? ' ('.$this->notProduction.')'
            : '';
    }

    /**
     * Why any silo set to live runs as a dry run here.
     *
     * @return string Empty where every silo runs in the mode it is set to.
     */
    public function capReason(): string
    {
        return array_any(array_keys($this->silos), fn (int|string $silo): bool => $this->capNote((string) $silo) !== '') ? $this->notProduction : '';
    }

    /**
     * The account group a silo keeps one kind of listing in, or empty when it has none.
     *
     * @param  string  $silo  A silo name.
     * @param  Kind  $kind  The kind of listing.
     */
    public function account(string $silo, Kind $kind): string
    {
        return $this->silos[$silo]['accounts'][$kind->value] ?? '';
    }

    /**
     * The silo that owns an account group, or null when no silo does.
     *
     * @param  string  $account  An account group, `accounts/123`.
     */
    public function owner(string $account): ?string
    {
        return $this->owners($account)[0] ?? null;
    }

    /**
     * The distinct silos that claim an account group.
     *
     * @return list<string>
     */
    public function owners(string $account): array
    {
        $owners = [];
        foreach ($this->silos as $name => $silo) {
            if ($account !== '' && in_array($account, $silo['accounts'], true)) {
                $owners[] = (string) $name;
            }
        }

        return $owners;
    }
}
