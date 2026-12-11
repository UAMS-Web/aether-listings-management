<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * An account's notification setting, through the Notifications API. It stores nothing.
 */
final readonly class NotificationsGateway
{
    /** The Notifications API. */
    private const string URL = 'https://mybusinessnotifications.googleapis.com/v1';

    /**
     * @param  Client  $client  Signs and sends each request.
     * @param  ReadBudget  $budget  The pace of this API's reads.
     */
    public function __construct(private Client $client, private ReadBudget $budget = new ReadBudget) {}

    /**
     * The account's setting.
     *
     * @param  string  $account  The account, `accounts/123`.
     */
    public function get(string $account): NotificationSetting
    {
        return $this->setting($this->budget->read(fn (): array => $this->client->request('GET', $this->url($account))));
    }

    /**
     * Set the topic and the notification types. An empty list of types turns notifications off.
     *
     * @param  string  $account  The account, `accounts/123`.
     * @param  string  $pubsubTopic  The Pub/Sub topic, `projects/p/topics/t`.
     * @param  list<string>  $types  The notification types to send.
     * @return NotificationSetting The setting as Google now holds it.
     */
    public function update(string $account, string $pubsubTopic, array $types): NotificationSetting
    {
        return $this->setting($this->client->request('PATCH', $this->url($account), ['updateMask' => 'pubsubTopic,notificationTypes'], [
            'name' => $account.'/notificationSetting',
            'pubsubTopic' => $pubsubTopic,
            'notificationTypes' => $types,
        ]));
    }

    /**
     * The URL of an account's setting.
     */
    private function url(string $account): string
    {
        return self::URL.'/'.$account.'/notificationSetting';
    }

    /**
     * A setting from Google's resource.
     *
     * @param  array<array-key, mixed>  $data  The `NotificationSetting` resource.
     */
    private function setting(array $data): NotificationSetting
    {
        $types = array_filter(Values::arr($data['notificationTypes'] ?? null), is_string(...));

        return new NotificationSetting(Values::str($data['pubsubTopic'] ?? null), array_values($types));
    }
}
