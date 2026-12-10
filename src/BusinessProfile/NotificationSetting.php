<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * Where an account's notifications go, and which ones.
 */
final readonly class NotificationSetting
{
    /**
     * @param  string  $pubsubTopic  The Pub/Sub topic, `projects/p/topics/t`; empty for none.
     * @param  list<string>  $types  The notification types sent, such as `NEW_REVIEW`.
     */
    public function __construct(
        public string $pubsubTopic,
        public array $types,
    ) {}
}
