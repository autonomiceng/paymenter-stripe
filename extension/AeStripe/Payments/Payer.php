<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

/** Who is paying an invoice now: the customer on the card form or with a saved card, or an automatic charge. */
enum Payer
{
    case Form;
    case SavedCard;
    /** The automatic renewal's charge: core's console charge, or the first Domains renewal charge. */
    case Renewal;
    /** The renewal schedule's own due retry. */
    case Retry;
}
