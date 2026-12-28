<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\WriteDecision;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\WriteGate;

/**
 * Whether a change to a Google account is sent from this host.
 *
 * @command  vendor/bin/pest tests/Unit/WriteGateTest.php
 */
covers(WriteGate::class, WriteDecision::class);

/**
 * A silo with a location account group and a provider account group.
 *
 * @return array{brand: ?string, title_brand: string, location_prefix: ?string, accounts: array{provider: string, location: string}}
 */
function gateSilo(string $provider, string $location): array
{
    return ['brand' => null, 'title_brand' => '', 'location_prefix' => null, 'accounts' => ['provider' => $provider, 'location' => $location]];
}

it('allows a change to the account of a live silo on the production host', function (): void {
    $gate = new WriteGate(new Silos(['uams' => gateSilo('accounts/1', 'accounts/2')], ['uams' => 'live'], true));

    expect($gate->forReply('accounts/1'))->toEqual(WriteDecision::allow())
        ->and($gate->forNotificationSetting('accounts/2')->allowed)->toBeTrue()
        ->and($gate->forNotificationSetting('accounts/2')->reason)->toBe('');
});

it('blocks the notification setting of an account that is not live on the production host', function (string $mode, bool $production, string $reason): void {
    $gate = new WriteGate(new Silos(['uams' => gateSilo('accounts/1', 'accounts/2')], ['uams' => $mode], $production));

    expect($gate->forNotificationSetting('accounts/2'))->toEqual(WriteDecision::block($reason));
})->with([
    'off' => ['off', true, 'The silo uams is off, so the notification setting is not sent to Google.'],
    'a dry run' => ['dry-run', true, 'The silo uams is a dry run, so the notification setting is not sent to Google.'],
    'live elsewhere' => ['live', false, 'This is not the production host, so the notification setting is not sent to Google for the silo uams.'],
    'no mode' => ['', true, 'The silo uams is off, so the notification setting is not sent to Google.'],
]);

it('says why this is not the production host', function (): void {
    $gate = new WriteGate(new Silos(['uams' => gateSilo('accounts/1', 'accounts/2')], ['uams' => 'live'], false, 'a reason'));

    expect($gate->forReply('accounts/1'))->toEqual(WriteDecision::block('This is not the production host (a reason), so a reply is not sent to Google for the silo uams.'));
});

it('blocks an account no silo owns', function (string $account): void {
    $gate = new WriteGate(new Silos(['uams' => gateSilo('accounts/1', 'accounts/2')], ['uams' => 'live'], true));

    expect($gate->forNotificationSetting($account)->allowed)->toBeFalse()
        ->and($gate->forNotificationSetting($account)->reason)->toBe('No silo is set up for '.$account.', so the notification setting is not sent to Google.');
})->with(['accounts/3', '']);

/**
 * The decision about an account that both of two silos claim, one live and one off.
 *
 * @param  string  $live  The silo that is live, `a` or `b`.
 * @param  string  $first  The silo configured first, `a` or `b`.
 */
function gateConflict(string $live, string $first): WriteDecision
{
    $other = fn (string $name): string => $name === 'a' ? 'b' : 'a';
    $silos = [$first => gateSilo('accounts/1', 'accounts/2'), $other($first) => gateSilo('accounts/1', 'accounts/2')];

    return new WriteGate(new Silos($silos, [$live => 'live', $other($live) => 'off'], true))->forNotificationSetting('accounts/2');
}

it('blocks an account two silos claim, whichever is live and whichever is listed first', function (string $live, string $first): void {
    $second = $first === 'a' ? 'b' : 'a';
    $decision = gateConflict($live, $first);

    expect($decision->allowed)->toBeFalse()
        ->and($decision->reason)->toBe('The silos '.$first.' and '.$second.' both claim accounts/2, so the notification setting is not sent to Google until one of them gives it up.');
})->with([
    'a live, a first' => ['a', 'a'],
    'a live, b first' => ['a', 'b'],
    'b live, a first' => ['b', 'a'],
    'b live, b first' => ['b', 'b'],
]);
