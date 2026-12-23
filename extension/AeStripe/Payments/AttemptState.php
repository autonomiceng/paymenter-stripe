<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

enum AttemptState: string
{
    case Prepared = 'prepared';
    case Sent = 'sent';
    /** The customer must authenticate. */
    case Action = 'action';
    case Declined = 'form_declined';
    case Funds = 'funds';
    /** Cancellation is owed. */
    case Retiring = 'retiring';
    case Hold = 'hold';
}
