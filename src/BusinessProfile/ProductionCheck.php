<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * Whether this run is on production, and what is missing where it is not.
 *
 * It is the one check every write to Google rests on: `Silos` caps a live silo at
 * a dry run where it fails, and the sync, the closing of orphaned listings, the
 * replies and the notification setting all ask `Silos` for the mode.
 *
 * Two things have to agree with the run. The production host is compared with the
 * application's URL, which a copy of the site can carry over in its environment file.
 * The marker is a file outside the application's folder, named in the configuration,
 * that holds the folder the live site is in. A copied environment file names the
 * marker but does not carry it, and a copy in another folder of the same server
 * finds a marker that names the first folder, so neither writes anything. A copy of
 * the whole disk carries the marker too, and is not told apart.
 */
final readonly class ProductionCheck
{
    /**
     * @param  string  $reason  Why this is not production, with no capital or full stop of its own; empty on production.
     * @param  string  $fix  What to set where this is the live site after all, as a sentence; empty where nothing suggests it is.
     */
    public function __construct(
        public string $reason = '',
        public string $fix = '',
    ) {}

    /**
     * Check the run against the configuration.
     *
     * @param  string  $host  The host in the application's URL.
     * @param  string  $productionHost  The configured production host.
     * @param  string  $folder  The folder the site is in, as an absolute path.
     * @param  string  $marker  The configured path of the marker file.
     * @param  ?string  $content  What the marker file holds, or null where it does not exist or cannot be read.
     */
    public static function of(string $host, string $productionHost, string $folder, string $marker, ?string $content): self
    {
        if (trim($productionHost) === '') {
            return new self('BUSINESS_PROFILE_PRODUCTION_HOST is not set');
        }

        if (! Mode::isProductionHost($host, $productionHost)) {
            return new self('the host in APP_URL is not the one in BUSINESS_PROFILE_PRODUCTION_HOST');
        }

        $folder = self::path($folder);
        $marker = self::path($marker);
        $fix = sprintf("If this is the live site, put the line %s in a file outside the site's folder, set BUSINESS_PROFILE_PRODUCTION_MARKER in its environment file to the path of that file, then refresh the configuration cache.", $folder);

        if ($marker === '') {
            return new self('BUSINESS_PROFILE_PRODUCTION_MARKER is not set', $fix);
        }

        // A marker inside the folder is copied with it, so it would tell a copy from nothing
        if (str_starts_with($marker.'/', $folder.'/')) {
            return new self("the file BUSINESS_PROFILE_PRODUCTION_MARKER names is inside the site's folder", $fix);
        }

        if ($content === null) {
            return new self('the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not exist or cannot be read', $fix);
        }

        return self::names($content, $folder)
            ? new self
            : new self('the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not name this folder', $fix);
    }

    /**
     * Whether the marker names the site's folder, or a folder above it.
     *
     * The first line is the folder, so a note below it does no harm. An empty line or the root folder names nothing,
     * so a mistake is never read as "any folder". Paths compare with their letter case.
     */
    private static function names(string $content, string $folder): bool
    {
        $named = self::path((string) strtok(trim($content), "\r\n"));

        return $named !== '' && str_starts_with($folder.'/', $named.'/');
    }

    /**
     * A path with forward slashes and none at its end.
     */
    private static function path(string $path): string
    {
        return rtrim(str_replace('\\', '/', trim($path)), '/');
    }

    /**
     * Whether this run is on production.
     */
    public function passes(): bool
    {
        return $this->reason === '';
    }
}
