<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use Statamic\Facades\Addon;

/**
 * The retention limit read from the add-on's Control Panel settings.
 *
 * With nothing saved the limit is on, at 30 days. A saved day count that is not
 * a whole number of at least 1 also reads as 30, so a bad value never means
 * "keep everything".
 */
final class RetentionSettings implements RetentionPolicy
{
    private const string PACKAGE = 'uams-web/aether-listings-management';

    private const int DEFAULT_DAYS = 30;

    /**
     * The settings blueprint Statamic builds the add-on's settings page from.
     *
     * @return array<string, mixed>
     */
    public static function blueprint(): array
    {
        return [
            'tabs' => [
                'main' => [
                    'sections' => [
                        [
                            'display' => 'Google data retention',
                            'fields' => [
                                [
                                    'handle' => 'limit_retention',
                                    'field' => [
                                        'type' => 'toggle',
                                        'display' => 'Limit how long Google data is stored',
                                        'instructions' => 'Reviews and performance metrics fetched from Google are deleted once they have been stored for the number of days below. The default of 30 days rests on the content-storage text of the Google Business Profile API policies, so a longer limit, or none, is this site\'s own choice.',
                                        'default' => true,
                                    ],
                                ],
                                [
                                    'handle' => 'retention_days',
                                    'field' => [
                                        'type' => 'integer',
                                        'display' => 'Days to keep',
                                        'instructions' => 'Counted from the day a copy was first stored.',
                                        'default' => self::DEFAULT_DAYS,
                                        'validate' => ['integer', 'min:1'],
                                        'if' => ['limit_retention' => true],
                                    ],
                                ],
                            ],
                        ],
                        [
                            'display' => 'Reply history',
                            'fields' => [
                                [
                                    'handle' => 'reply_history_days',
                                    'field' => [
                                        'type' => 'integer',
                                        'display' => 'Days to keep reply history',
                                        'instructions' => 'Who drafted, approved and sent each review reply, with the text. Leave empty to keep it for good.',
                                        'validate' => ['nullable', 'integer', 'min:1'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * The most days a stored copy is kept, or null when the limit is off.
     */
    public function days(): ?int
    {
        // The saved values: Statamic's resolved ones read an empty toggle and an off one alike
        $settings = Addon::get(self::PACKAGE)->settings()->raw();

        $toggle = $settings['limit_retention'] ?? true;

        // The limit is on unless it was saved as off: an empty or unreadable value leaves it on
        if (filter_var($toggle === '' ? true : $toggle, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === false) {
            return null;
        }

        $days = filter_var($settings['retention_days'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($days) ? $days : self::DEFAULT_DAYS;
    }
}
