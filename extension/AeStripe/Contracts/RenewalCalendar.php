<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Contracts;

use App\Models\{Invoice, Service};

/** Optional host calendar. Both reads can run under the payment lock. */
interface RenewalCalendar
{
    public function timeZone(Invoice $invoice): string;

    /** The invoice date due for the current paid term, as Y-m-d. */
    public function dueDay(Service $service): ?string;
}
