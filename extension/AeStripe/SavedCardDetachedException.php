<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

// Stripe showed that this saved card is no longer the customer's, so the payment was refused without charging it.
final class SavedCardDetachedException extends \App\Exceptions\DisplayException {}
