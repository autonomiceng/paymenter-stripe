<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Contracts;

use App\Models\User;

/** Saved-card state other extensions read and report, so none reads AE Stripe's stored records; see docs/saved-cards.md. */
interface SavedCardOwner
{
    public function savedCards(User $user, iterable $agreements): array;
    public function markSavedCardMissing(User $user, string $reference, string $version): bool;
}
