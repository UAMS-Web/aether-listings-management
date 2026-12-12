<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\NotificationSetting;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\NotificationsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\WriteGate;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\NotificationSetup;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\SetupResult;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\SetupStatus;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

/**
 * Pointing an account's review notifications at this add-on's topic, on a fake transport.
 *
 * @command  vendor/bin/pest tests/Unit/Notifications/NotificationSetupTest.php
 */
covers(NotificationSetup::class, SetupResult::class, SetupStatus::class);

const SETUP_TOPIC = 'projects/p/topics/reviews';

/**
 * The setup over a transport, for a live silo on the production host unless said otherwise.
 */
function setupOn(FakeTransport $transport, string $mode = 'live', bool $production = true, string $topic = SETUP_TOPIC, string $account = 'accounts/2'): NotificationSetup
{
    $gateways = new Gateways;
    $silo = ['brand' => null, 'title_brand' => '', 'location_prefix' => null, 'accounts' => ['provider' => 'accounts/1', 'location' => $account]];
    $gate = new WriteGate(new Silos(['uams' => $silo], ['uams' => $mode], $production));

    return new NotificationSetup(new NotificationsGateway($gateways->client($transport), $gateways->budget()), $gate, $topic);
}

/**
 * A Google answer for the setting.
 *
 * @param  list<string>  $types
 */
function settingAnswer(string $topic, array $types): HttpResponse
{
    return FakeTransport::json(['pubsubTopic' => $topic, 'notificationTypes' => $types]);
}

it('adds both review types to an account with no setting, and reads the result back', function (): void {
    $transport = Gateways::answering(settingAnswer('', []), settingAnswer(SETUP_TOPIC, ['NEW_REVIEW', 'UPDATED_REVIEW']));

    $result = setupOn($transport)->ensure('accounts/2');

    expect($result->status)->toBe(SetupStatus::Added)
        ->and($result->status->changed())->toBeTrue()
        ->and($result->message)->toBe('Review notifications for accounts/2 now go to '.SETUP_TOPIC.'.')
        ->and($result->setting)->toEqual(new NotificationSetting(SETUP_TOPIC, ['NEW_REVIEW', 'UPDATED_REVIEW']))
        ->and(array_column($transport->apiRequests(), 'method'))->toBe(['GET', 'PATCH', 'GET'])
        ->and(json_decode((string) $transport->writes()[0]['body'], true))->toBe(['name' => 'accounts/2/notificationSetting', 'pubsubTopic' => SETUP_TOPIC, 'notificationTypes' => ['NEW_REVIEW', 'UPDATED_REVIEW']]);
});

it('keeps the types already on the configured topic and adds only the missing review types', function (): void {
    $transport = Gateways::answering(settingAnswer(SETUP_TOPIC, ['GOOGLE_UPDATE', 'NEW_REVIEW']), settingAnswer(SETUP_TOPIC, ['GOOGLE_UPDATE', 'NEW_REVIEW', 'UPDATED_REVIEW']));

    $result = setupOn($transport)->ensure('accounts/2');

    expect($result->status)->toBe(SetupStatus::Added)
        ->and((array_values((array) (json_decode((string) $transport->writes()[0]['body'], true))))[2])->toBe(['GOOGLE_UPDATE', 'NEW_REVIEW', 'UPDATED_REVIEW']);
});

it('writes nothing when the setting is already as wanted, so running it twice changes nothing', function (): void {
    $transport = Gateways::answering(settingAnswer(SETUP_TOPIC, ['UPDATED_REVIEW', 'NEW_REVIEW', 'GOOGLE_UPDATE']));

    $result = setupOn($transport)->ensure('accounts/2');

    expect($result->status)->toBe(SetupStatus::Unchanged)
        ->and($result->status->changed())->toBeFalse()
        ->and($result->message)->toBe('accounts/2 already sends review notifications to '.SETUP_TOPIC.'.')
        ->and($transport->writes())->toBe([]);
});

it('leaves an account that names another topic alone and says which', function (): void {
    $transport = Gateways::answering(settingAnswer('projects/other/topics/theirs', ['NEW_REVIEW']));

    $result = setupOn($transport)->ensure('accounts/2');

    expect($result->status)->toBe(SetupStatus::Conflict)
        ->and($result->status->changed())->toBeFalse()
        ->and($result->message)->toBe('accounts/2 already sends notifications to projects/other/topics/theirs, not '.SETUP_TOPIC.', so it was left as it is.')
        ->and($transport->writes())->toBe([]);
});

it('sends no write for an account the gate refuses, and gives the gate reason', function (string $mode, bool $production, string $account, string $reason): void {
    $transport = Gateways::answering(settingAnswer('', []));

    $result = setupOn($transport, $mode, $production)->ensure($account);

    expect($result->status)->toBe(SetupStatus::Blocked)
        ->and($result->message)->toBe($reason)
        ->and($transport->writes())->toBe([]);
})->with([
    'a silo that is off' => ['off', true, 'accounts/2', 'The silo uams is off, so the notification setting is not sent to Google.'],
    'a dry run' => ['dry-run', true, 'accounts/2', 'The silo uams is a dry run, so the notification setting is not sent to Google.'],
    'a host that is not production' => ['live', false, 'accounts/2', 'This is not the production host, so the notification setting is not sent to Google for the silo uams.'],
]);

it('fails when no topic is configured, before asking Google anything', function (): void {
    $transport = Gateways::answering(settingAnswer('', []));

    $result = setupOn($transport, topic: '  ')->ensure('accounts/2');

    expect($result->status)->toBe(SetupStatus::Failed)
        ->and($result->message)->toBe('No notification topic is configured, so nothing was changed for accounts/2.')
        ->and($transport->apiRequests())->toBe([]);
});

it('names a refusal from Google', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['error' => ['message' => 'Permission denied']], 403));

    $result = setupOn($transport)->ensure('accounts/2');

    expect($result->status)->toBe(SetupStatus::Failed)
        ->and($result->message)->toContain('Google refused the notification setting for accounts/2:')
        ->and($result->message)->toContain('Permission denied');
});

it('reports a setting that did not read back as wanted', function (): void {
    $transport = Gateways::answering(settingAnswer('', []), settingAnswer(SETUP_TOPIC, ['NEW_REVIEW']));

    $result = setupOn($transport)->ensure('accounts/2');

    expect($result->status)->toBe(SetupStatus::Failed)
        ->and($result->message)->toBe('Google did not keep the notification setting for accounts/2: it now holds '.SETUP_TOPIC.' with NEW_REVIEW.')
        ->and($result->setting)->toEqual(new NotificationSetting(SETUP_TOPIC, ['NEW_REVIEW']));
});

it('describes a read-back with no topic and no types', function (): void {
    $transport = Gateways::answering(settingAnswer('', []), settingAnswer('', []));

    $result = setupOn($transport)->ensure('accounts/2');

    expect($result->message)->toBe('Google did not keep the notification setting for accounts/2: it now holds no topic with no types.');
});
