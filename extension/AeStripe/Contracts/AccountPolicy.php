<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Contracts;

use App\Models\User;

/**
 * A host's rule that an account pays each invoice once and keeps no card. The host binds its implementation in the
 * container; with none bound every account may save cards and use Auto Pay. What it refuses: Payments/Rules::oneTimeOnly.
 * AE Stripe may ask inside its user lock with a freshly read user, so read current state, not a cached model.
 */
interface AccountPolicy
{
    public function oneTimeOnly(User $user): bool;
}
