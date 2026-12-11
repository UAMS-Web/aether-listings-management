<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\NotificationSetting;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\NotificationsGateway;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

/**
 * The notification setting, on a fake transport. Google has no list of them to page through.
 *
 * @command  vendor/bin/pest tests/Unit/BusinessProfile/NotificationsGatewayTest.php
 */
function notificationsOn(FakeTransport $transport): NotificationsGateway
{
    $gateways = new Gateways;

    return new NotificationsGateway($gateways->client($transport), $gateways->budget());
}

it('reads an account setting, and an unset one as empty', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['name' => 'accounts/1/notificationSetting', 'pubsubTopic' => 'projects/p/topics/t', 'notificationTypes' => ['NEW_REVIEW', 'UPDATED_REVIEW']]));

    expect(notificationsOn($transport)->get('accounts/1'))->toEqual(new NotificationSetting('projects/p/topics/t', ['NEW_REVIEW', 'UPDATED_REVIEW']))
        ->and($transport->apiRequests()[0]['url'])->toBe('https://mybusinessnotifications.googleapis.com/v1/accounts/1/notificationSetting')
        ->and(notificationsOn(new FakeTransport)->get('accounts/1'))->toEqual(new NotificationSetting('', []));
});

it('keeps only type names, as a list', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['notificationTypes' => [7, 'NEW_REVIEW']]));

    expect(notificationsOn($transport)->get('accounts/1')->types)->toBe(['NEW_REVIEW']);
});

it('sets the topic and the types, and returns what Google holds', function (): void {
    $transport = Gateways::answering(FakeTransport::json(['pubsubTopic' => 'projects/p/topics/t', 'notificationTypes' => ['NEW_REVIEW']]));

    $setting = notificationsOn($transport)->update('accounts/1', 'projects/p/topics/t', ['NEW_REVIEW']);

    expect($setting->types)->toBe(['NEW_REVIEW'])
        ->and($transport->apiRequests()[0]['method'])->toBe('PATCH')
        ->and($transport->apiRequests()[0]['url'])->toBe('https://mybusinessnotifications.googleapis.com/v1/accounts/1/notificationSetting?updateMask=pubsubTopic%2CnotificationTypes')
        ->and(json_decode((string) $transport->apiRequests()[0]['body'], true))->toBe(['name' => 'accounts/1/notificationSetting', 'pubsubTopic' => 'projects/p/topics/t', 'notificationTypes' => ['NEW_REVIEW']]);
});

it('names a refusal, retries a refused read and does not retry a write', function (): void {
    $denied = Gateways::answering(FakeTransport::json(['error' => ['message' => 'Permission denied']], 403));
    $slow = Gateways::answering(FakeTransport::json([], 429));
    $write = Gateways::answering(FakeTransport::json([], 429));

    expect(fn (): NotificationSetting => notificationsOn($denied)->get('accounts/1'))->toThrow(ApiException::class, 'Permission denied')
        ->and(fn (): NotificationSetting => notificationsOn($slow)->get('accounts/1'))->toThrow(ApiException::class)
        ->and($slow->apiRequests())->toHaveCount(4)
        ->and(fn (): NotificationSetting => notificationsOn($write)->update('accounts/1', 't', []))->toThrow(ApiException::class)
        ->and($write->apiRequests())->toHaveCount(1);
});
