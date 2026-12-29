<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Kind;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;

/**
 * Silos and modes as configuration: which silo serves a brand, the account
 * group for each kind, and the mode a silo actually runs in.
 *
 * @command  vendor/bin/pest tests/Unit/BusinessProfile/SilosTest.php
 */
/**
 * @param  array<array-key, mixed>  $modes
 */
function testSilos(array $modes = [], bool $production = true): Silos
{
    return Silos::fromConfig([
        'main' => ['brand' => null, 'accounts' => ['provider' => 'accounts/mp', 'location' => 'accounts/ml']],
        'partner' => ['brand' => 'partner', 'accounts' => ['provider' => 'accounts/pp', 'location' => 'accounts/pl']],
        'broken' => 'not an array',
        7 => ['brand' => '', 'accounts' => ['location' => 'accounts/7l']],
    ], $modes, $production);
}

it("reads each silo's title brand and location prefix, defaulting to UAMS Health where none is set", function (): void {
    $silos = Silos::fromConfig([
        'main' => ['brand' => null, 'accounts' => []],
        'children' => ['brand' => 'children', 'title_brand' => " Arkansas Children's ", 'location_prefix' => '', 'accounts' => []],
        'partner' => ['brand' => 'partner', 'title_brand' => '  ', 'location_prefix' => ' Partner ', 'accounts' => []],
    ], [], true);

    expect($silos->titleBrand('main'))->toBe('UAMS Health')
        ->and($silos->titleBrand('children'))->toBe("Arkansas Children's")
        ->and($silos->titleBrand('partner'))->toBe('UAMS Health')
        ->and($silos->titleBrand('unknown'))->toBe('UAMS Health')
        ->and($silos->titleBrand(null))->toBe('UAMS Health')
        ->and($silos->locationPrefix('main'))->toBe('UAMS Health')
        ->and($silos->locationPrefix('children'))->toBe('')
        ->and($silos->locationPrefix('partner'))->toBe('Partner')
        ->and($silos->locationPrefix('unknown'))->toBe('UAMS Health')
        ->and($silos->locationPrefix(null))->toBe('UAMS Health');
});

it('caps a live mode at dry run off production and treats anything unknown as off', function (mixed $configured, bool $production, Mode $expected): void {
    expect(Mode::effective($configured, $production))->toBe($expected);
})->with([
    'live on production' => ['live', true, Mode::Live],
    'live elsewhere' => ['live', false, Mode::DryRun],
    'dry run on production' => ['dry-run', true, Mode::DryRun],
    'dry run elsewhere' => ['dry-run', false, Mode::DryRun],
    'off' => ['off', true, Mode::Off],
    'unknown' => ['Live', true, Mode::Off],
    'none' => [null, true, Mode::Off],
    'not a string' => [true, true, Mode::Off],
]);

it('finds the silo for a brand, and the default silo for no brand', function (): void {
    $silos = testSilos();

    expect($silos->forBrand('partner'))->toBe('partner')
        ->and($silos->forBrand(null))->toBe('main')
        ->and($silos->forBrand(''))->toBe('main')
        ->and($silos->forBrand('unknown'))->toBeNull();
});

it('has no silo for no brand when no silo serves the default brand', function (): void {
    $silos = Silos::fromConfig(['partner' => ['brand' => 'partner', 'accounts' => ['provider' => 'a', 'location' => 'b']]], [], true);

    expect($silos->forBrand(null))->toBeNull();
});

it('reads each silo account groups and keeps a silo with a group missing', function (): void {
    $silos = testSilos();

    expect($silos->account('main', Kind::Provider))->toBe('accounts/mp')
        ->and($silos->account('partner', Kind::Location))->toBe('accounts/pl')
        ->and($silos->account('7', Kind::Provider))->toBe('')
        ->and($silos->account('7', Kind::Location))->toBe('accounts/7l')
        ->and($silos->account('unknown', Kind::Location))->toBe('')
        ->and($silos->has('broken'))->toBeTrue()
        ->and($silos->account('broken', Kind::Location))->toBe('')
        ->and($silos->has('unknown'))->toBeFalse();
});

it('names the silo that owns an account group', function (): void {
    $silos = testSilos();

    expect($silos->owner('accounts/ml'))->toBe('main')
        ->and($silos->owner('accounts/pp'))->toBe('partner')
        ->and($silos->owner('accounts/parked'))->toBeNull();
});

it('reads each silo mode and caps it by environment', function (): void {
    $modes = ['main' => 'live', 'partner' => 'dry-run', 'broken' => ['live']];

    expect(testSilos($modes)->mode('main'))->toBe(Mode::Live)
        ->and(testSilos($modes, production: false)->mode('main'))->toBe(Mode::DryRun)
        ->and(testSilos($modes)->mode('partner'))->toBe(Mode::DryRun)
        ->and(testSilos($modes)->mode('broken'))->toBe(Mode::Off)
        ->and(testSilos($modes)->mode('7'))->toBe(Mode::Off);
});

it('returns a numeric silo name as a string', function (): void {
    $silos = Silos::fromConfig([7 => ['brand' => 'seven', 'accounts' => ['provider' => 'accounts/7p', 'location' => 'accounts/7l']]], [7 => 'live'], true);

    expect($silos->forBrand('seven'))->toBe('7')
        ->and($silos->owner('accounts/7p'))->toBe('7')
        ->and($silos->mode('7'))->toBe(Mode::Live)
        ->and($silos->account('7', Kind::Location))->toBe('accounts/7l');
});

it('treats only the configured production host as production, and no host when none is configured', function (string $host, string $production, bool $expected): void {
    expect(Mode::isProductionHost($host, $production))->toBe($expected);
})->with([
    'the production host' => ['health.example.test', 'health.example.test', true],
    'in another letter case' => ['Health.Example.Test', ' health.example.test ', true],
    'with spaces around the host' => [' health.example.test ', 'health.example.test', true],
    'another host' => ['staging.example.test', 'health.example.test', false],
    'none configured' => ['health.example.test', '', false],
    'none configured and no host' => ['', '', false],
    'only spaces configured' => ['', '  ', false],
]);

it('finds all the silos claiming a shared group in either order', function (bool $reverse): void {
    $configuration = [
        'main' => ['brand' => null, 'accounts' => ['provider' => 'accounts/55', 'location' => 'accounts/55']],
        'partner' => ['brand' => 'partner', 'accounts' => ['provider' => 'accounts/66', 'location' => 'accounts/55']],
        'incomplete' => ['accounts' => []],
    ];
    $silos = Silos::fromConfig($reverse ? array_reverse($configuration, true) : $configuration, [], true);
    $order = $reverse ? ['partner', 'main'] : ['main', 'partner'];

    expect($silos->owners('accounts/55'))->toBe($order)
        ->and($silos->owner('accounts/55'))->toBe($order[0])
        ->and($silos->owners('accounts/66'))->toBe(['partner'])
        ->and($silos->owners(''))->toBe([])
        ->and($silos->owners('accounts/99'))->toBe([]);
})->with([false, true]);

it('says why a silo set to live is capped, and only that one', function (): void {
    $silo = ['brand' => null, 'title_brand' => '', 'location_prefix' => null, 'accounts' => ['provider' => 'accounts/1', 'location' => 'accounts/2']];
    $silos = new Silos([7 => $silo, 'dry' => $silo, 'none' => $silo], [7 => 'live', 'dry' => 'dry-run'], false, 'a reason');

    expect($silos->capNote('7'))->toBe(' (a reason)')
        ->and([$silos->capNote('dry'), $silos->capNote('none'), $silos->capNote(null)])->toBe(['', '', ''])
        ->and($silos->capReason())->toBe('a reason')
        // No silo is set to live, so nothing is capped
        ->and(new Silos(['dry' => $silo], ['dry' => 'dry-run'], false, 'a reason')->capReason())->toBe('')
        // A dry run that was asked for has no reason to give
        ->and(new Silos([7 => $silo], [7 => 'live'], false)->capNote('7'))->toBe('')
        ->and(new Silos([7 => $silo], [7 => 'live'], false)->capReason())->toBe('');
});
