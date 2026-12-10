<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * Google gave no answer about what was asked: nothing was sent, or the sign-in
 * failed (a refused token exchange, or HTTP 401).
 *
 * A subclass of the general failure, so a handler of that still catches it, while
 * the code that reads many listings can tell it from a refusal of one of them.
 */
final class UnavailableException extends ApiException {}
