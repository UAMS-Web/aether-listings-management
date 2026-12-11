<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Action;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Outcome;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SyncItem;

/**
 * What a run did with one listing: the sync's outcome, or why it was held back
 * before the sync saw it.
 */
final readonly class SyncStep
{
    /**
     * @param  SyncItem  $item  The listing.
     * @param  Mode  $mode  The mode its silo ran in.
     * @param  ?Outcome  $outcome  What the sync did, or null where the listing was held back.
     * @param  ?string  $held  Why it was held back, written for a person, or null where the sync saw it.
     * @param  bool  $waiting  Whether a later run can clear what held it, with no one acting.
     */
    public function __construct(
        public SyncItem $item,
        public Mode $mode,
        public ?Outcome $outcome,
        public ?string $held,
        public bool $waiting,
    ) {}

    /**
     * What was decided: for a listing the sync never reached, a skip where it is
     * only waiting and a review where a person has to look.
     */
    public function action(): Action
    {
        return $this->outcome->action ?? ($this->waiting ? Action::Skip : Action::Review);
    }

    /**
     * Why, written for a person.
     */
    public function reason(): string
    {
        return $this->outcome->reason ?? (string) $this->held;
    }
}
