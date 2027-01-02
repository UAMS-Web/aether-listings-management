<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ProductionCheck;

/**
 * What makes a run production, and what is said where it is not.
 *
 * @command  vendor/bin/pest tests/Unit/BusinessProfile/ProductionCheckTest.php
 */
covers(ProductionCheck::class);

it('says why a run is not on the production host', function (string $host, string $production, string $reason): void {
    $check = ProductionCheck::of($host, $production, '/home/site/current', '/home/marker', '/home/site/current');

    // The host alone says this is not the live site, so nothing is offered to set
    expect([$check->passes(), $check->reason, $check->fix])->toBe([false, $reason, '']);
})->with([
    'none configured' => ['health.example.test', ' ', 'BUSINESS_PROFILE_PRODUCTION_HOST is not set'],
    'another host' => ['staging.example.test', 'health.example.test', 'the host in APP_URL is not the one in BUSINESS_PROFILE_PRODUCTION_HOST'],
    'no host' => ['', 'health.example.test', 'the host in APP_URL is not the one in BUSINESS_PROFILE_PRODUCTION_HOST'],
]);

it('passes on the production host where the marker names the folder', function (string $folder, string $marker, string $content): void {
    $check = ProductionCheck::of('Health.Example.Test', 'health.example.test', $folder, $marker, $content);

    expect([$check->passes(), $check->reason, $check->fix])->toBe([true, '', '']);
})->with([
    'the folder' => ['/home/site', '/home/marker', '/home/site'],
    'a slash at the end' => ['/home/site', '/home/marker', '/home/site/'],
    'spaces and a line ending around it' => ['/home/site', '/home/marker', "  /home/site \r\n"],
    'a note below the first line' => ['/home/site', '/home/marker', "/home/site\nthe live site"],
    'a folder above, for a deploy that makes one each time' => ['/home/site/releases/42', '/home/shared/marker', '/home/site'],
    'a Windows path' => ['C:\\Sites\\health', 'D:\\Keep\\marker', 'C:\\Sites\\health'],
    'a Windows folder written with forward slashes' => ['C:\\Sites\\health', 'D:\\Keep\\marker', 'C:/Sites/health'],
    'a line of spaces above the folder' => ['/home/site', '/home/marker', "   \n/home/site"],
    'a marker beside the folder, sharing the start of its name' => ['/home/site', '/home/site-marker', '/home/site'],
]);

it('refuses a copy that kept the production host', function (?string $content, string $marker, string $reason): void {
    $check = ProductionCheck::of('health.example.test', 'health.example.test', '/home/site', $marker, $content);

    // The host is right, so this may be the live site after an update: say what to set
    expect([$check->passes(), $check->reason])->toBe([false, $reason])
        ->and($check->fix)->toBe("If this is the live site, put the line /home/site in a file outside the site's folder, set BUSINESS_PROFILE_PRODUCTION_MARKER in its environment file to the path of that file, then refresh the configuration cache.");
})->with([
    'no marker set' => [null, ' ', 'BUSINESS_PROFILE_PRODUCTION_MARKER is not set'],
    'no file there' => [null, '/home/marker', 'the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not exist or cannot be read'],
    'a marker inside the folder' => ['/home/site', '/home/site/storage/marker', "the file BUSINESS_PROFILE_PRODUCTION_MARKER names is inside the site's folder"],
    'a marker that is the folder' => ['/home/site', '/home/site', "the file BUSINESS_PROFILE_PRODUCTION_MARKER names is inside the site's folder"],
    'another folder on the same server' => ['/home/live', '/home/marker', 'the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not name this folder'],
    'a folder whose name only starts the same' => ['/home/sit', '/home/marker', 'the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not name this folder'],
    'a folder below this one' => ['/home/site/public', '/home/marker', 'the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not name this folder'],
    'an empty file' => ['', '/home/marker', 'the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not name this folder'],
    'a file of blank lines' => ["\n\n", '/home/marker', 'the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not name this folder'],
    'the root folder' => ['/', '/home/marker', 'the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not name this folder'],
    'a note first, then the folder' => ["the live site\n/home/site", '/home/marker', 'the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not name this folder'],
]);
