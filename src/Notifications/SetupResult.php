<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Notifications;

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\NotificationSetting;

/**
 * What became of one account's notification setup, written for a person.
 */
final readonly class SetupResult
{
    /**
     * @param  SetupStatus  $status  How it ended.
     * @param  string  $message  Why, in words a person can act on.
     * @param  ?NotificationSetting  $setting  The setting as Google holds it, where it was read.
     */
    public function __construct(
        public SetupStatus $status,
        public string $message,
        public ?NotificationSetting $setting = null,
    ) {}
}
