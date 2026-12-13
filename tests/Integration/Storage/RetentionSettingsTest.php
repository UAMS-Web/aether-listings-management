<?php

declare(strict_types=1);

use Statamic\Contracts\Addons\SettingsRepository;
use Statamic\Facades\Addon;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use UAMSWeb\Aether\People\ListingsManagement\Storage\RetentionPolicy;
use UAMSWeb\Aether\People\ListingsManagement\Storage\RetentionSettings;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeSettingsRepository;

/**
 * The retention settings in the Control Panel and the limit read from them.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/RetentionSettingsTest.php
 */
/**
 * Save these add-on settings for the rest of the test.
 *
 * @param  array<array-key, mixed>  $values  The settings.
 */
function saved(array $values): void
{
    app()->instance(SettingsRepository::class, new FakeSettingsRepository($values));
}

it('adds the limit toggle, on by default, and the day count, shown while it is on', function (): void {
    // The provider registers this blueprint as the add-on's settings
    expect(Addon::get('uams-web/aether-listings-management')->hasSettingsBlueprint())->toBeTrue();

    $blueprint = new Blueprint;
    $blueprint->setContents(RetentionSettings::blueprint());

    $fields = $blueprint->fields()->all();
    $toggle = $fields->get('limit_retention');
    $days = $fields->get('retention_days');
    if (! $toggle instanceof Field || ! $days instanceof Field) {
        throw new RuntimeException('The blueprint is missing a retention field.');
    }

    expect($fields->keys()->all())->toBe(['limit_retention', 'retention_days', 'reply_history_days'])
        ->and($toggle->type())->toBe('toggle')
        ->and($toggle->defaultValue())->toBeTrue()
        ->and($days->type())->toBe('integer')
        ->and($days->defaultValue())->toBe(30)
        ->and($days->get('if'))->toBe(['limit_retention' => true])
        ->and($days->get('validate'))->toBe(['integer', 'min:1'])
        ->and($toggle->get('display'))->toBe('Limit how long Google data is stored')
        ->and($toggle->get('instructions'))->toContain('deleted once they have been stored')
        ->and($days->get('display'))->toBe('Days to keep')
        ->and($days->get('instructions'))->toBe('Counted from the day a copy was first stored.')
        ->and(data_get(RetentionSettings::blueprint(), 'tabs.main.sections.0.display'))->toBe('Google data retention');

    // Kept for good until someone says otherwise
    $history = $fields->get('reply_history_days');

    if (! $history instanceof Field) {
        throw new RuntimeException('The blueprint is missing the history field.');
    }

    expect($history->type())->toBe('integer')
        ->and($history->defaultValue())->toBeNull()
        ->and($history->get('validate'))->toBe(['nullable', 'integer', 'min:1'])
        ->and($history->get('display'))->toBe('Days to keep reply history')
        ->and($history->get('instructions'))->toContain('Leave empty to keep it for good')
        ->and(data_get(RetentionSettings::blueprint(), 'tabs.main.sections.1.display'))->toBe('Reply history');
});

it('is the policy the stores are given', function (): void {
    expect(app(RetentionPolicy::class))->toBeInstanceOf(RetentionSettings::class);
});

it('limits storage to 30 days with nothing saved', function (): void {
    saved([]);

    expect((new RetentionSettings)->days())->toBe(30);
});

it('reads the saved settings', function (array $values, ?int $days): void {
    saved($values);

    expect((new RetentionSettings)->days())->toBe($days);
})->with([
    'a day count' => [['limit_retention' => true, 'retention_days' => 7], 7],
    'one day' => [['retention_days' => 1], 1],
    'more than 30 days' => [['retention_days' => '400'], 400],
    'the limit off' => [['limit_retention' => false, 'retention_days' => 7], null],
    'the limit off as text' => [['limit_retention' => 'false'], null],
    'a toggle saved empty' => [['limit_retention' => null], 30],
    'a toggle saved as empty text' => [['limit_retention' => ''], 30],
    'an unreadable toggle' => [['limit_retention' => 'enabled'], 30],
    'the limit off as a number' => [['limit_retention' => 0], null],
    'zero days' => [['retention_days' => 0], 30],
    'text for days' => [['retention_days' => 'forever'], 30],
]);
