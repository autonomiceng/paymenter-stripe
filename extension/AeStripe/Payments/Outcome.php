<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

/** What a Stripe read means for an invoice's payment. Callers choose only the words they show for it. */
enum Outcome
{
    /** Stripe has the money; settlement posts it. */
    case Paid;
    /** Funds are on the way. */
    case Funds;
    /** The customer must authenticate. */
    case Action;
    /** Nothing is decided yet. */
    case Pending;
    /** Staff must check this payment. */
    case Hold;
    /** The payment was refused with no funds taken; the fact's error names the reason. */
    case Declined;
    /** Canceled with no funds taken. */
    case Released;
}
