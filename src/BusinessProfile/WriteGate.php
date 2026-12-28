<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * Decides whether a change to a Google account is sent from this host.
 *
 * The listing sync writes only for a silo in live mode on the production host. A reply or an account
 * setting changes the same live accounts, so each asks here first: the account has to belong to exactly
 * one silo, and that silo has to be live on the production host. Anything else sends nothing, so a
 * staging copy with working credentials cannot delete a real reply or turn off a notification.
 */
final readonly class WriteGate
{
    /**
     * @param  Silos  $silos  The silos, their modes and whether this is the production host.
     */
    public function __construct(private Silos $silos) {}

    /**
     * Whether a reply on a listing in an account group may be posted, edited or deleted.
     *
     * @param  string  $account  The account group, `accounts/123`.
     */
    public function forReply(string $account): WriteDecision
    {
        return $this->decide($account, 'a reply');
    }

    /**
     * Whether the notification setting of an account group may be changed.
     *
     * An account-wide setting reaches every listing in the group, so an account two silos claim is never changed.
     *
     * @param  string  $account  The account group, `accounts/123`.
     */
    public function forNotificationSetting(string $account): WriteDecision
    {
        return $this->decide($account, 'the notification setting');
    }

    private function decide(string $account, string $what): WriteDecision
    {
        $owners = $this->silos->owners($account);

        if ($owners === []) {
            return WriteDecision::block('No silo is set up for '.$account.', so '.$what.' is not sent to Google.');
        }

        if (count($owners) > 1) {
            return WriteDecision::block('The silos '.implode(' and ', $owners).' both claim '.$account.', so '.$what.' is not sent to Google until one of them gives it up.');
        }

        $silo = $owners[0];

        return match ($this->silos->mode($silo)) {
            Mode::Live => WriteDecision::allow(),
            Mode::DryRun => WriteDecision::block($this->silos->isProduction
                ? 'The silo '.$silo.' is a dry run, so '.$what.' is not sent to Google.'
                : 'This is not the production host'.($this->silos->notProduction === '' ? '' : ' ('.$this->silos->notProduction.')').', so '.$what.' is not sent to Google for the silo '.$silo.'.'),
            Mode::Off => WriteDecision::block('The silo '.$silo.' is off, so '.$what.' is not sent to Google.'),
        };
    }
}
