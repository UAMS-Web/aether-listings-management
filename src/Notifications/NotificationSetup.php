<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Notifications;

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\NotificationSetting;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\NotificationsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\WriteGate;

/**
 * Point an account's review notifications at this add-on's topic without disturbing anyone else's.
 *
 * Google holds one setting and one topic for an account. Setup reads it first and adds only the review
 * types that are missing, keeps every other type, and leaves an account that already names another
 * topic alone. It writes only where `WriteGate` allows the account, and reads the result back.
 * Turning local intake off never calls this: the setting stays for any other subscriber.
 */
final readonly class NotificationSetup
{
    /** The review notification types the add-on needs. */
    public const array TYPES = ['NEW_REVIEW', 'UPDATED_REVIEW'];

    /**
     * @param  NotificationsGateway  $gateway  Reads and writes the setting.
     * @param  WriteGate  $gate  Says whether the account may be changed from this host.
     * @param  string  $topic  The topic this add-on reads, `projects/p/topics/t`.
     */
    public function __construct(private NotificationsGateway $gateway, private WriteGate $gate, private string $topic) {}

    /**
     * Make the account's setting carry the review types on this add-on's topic.
     *
     * @param  string  $account  The account, `accounts/123`.
     */
    public function ensure(string $account): SetupResult
    {
        if (trim($this->topic) === '') {
            return new SetupResult(SetupStatus::Failed, 'No notification topic is configured, so nothing was changed for '.$account.'.');
        }

        try {
            $current = $this->gateway->get($account);

            if ($current->pubsubTopic !== '' && $current->pubsubTopic !== $this->topic) {
                return new SetupResult(SetupStatus::Conflict, $account.' already sends notifications to '.$current->pubsubTopic.', not '.$this->topic.', so it was left as it is.', $current);
            }

            $wanted = array_values(array_unique([...$current->types, ...self::TYPES]));

            if ($current->pubsubTopic === $this->topic && array_diff(self::TYPES, $current->types) === []) {
                return new SetupResult(SetupStatus::Unchanged, $account.' already sends review notifications to '.$this->topic.'.', $current);
            }

            $decision = $this->gate->forNotificationSetting($account);

            if (! $decision->allowed) {
                return new SetupResult(SetupStatus::Blocked, $decision->reason, $current);
            }

            $this->gateway->update($account, $this->topic, $wanted);
            $now = $this->gateway->get($account);
        } catch (ApiException $apiException) {
            return new SetupResult(SetupStatus::Failed, 'Google refused the notification setting for '.$account.': '.$apiException->getMessage());
        }

        if ($now->pubsubTopic !== $this->topic || array_diff($wanted, $now->types) !== []) {
            return new SetupResult(SetupStatus::Failed, 'Google did not keep the notification setting for '.$account.': it now holds '.$this->describe($now).'.', $now);
        }

        return new SetupResult(SetupStatus::Added, 'Review notifications for '.$account.' now go to '.$this->topic.'.', $now);
    }

    private function describe(NotificationSetting $setting): string
    {
        return ($setting->pubsubTopic === '' ? 'no topic' : $setting->pubsubTopic).' with '.($setting->types === [] ? 'no types' : implode(', ', $setting->types));
    }
}
