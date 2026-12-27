<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Real Paymenter harnesses move time with Carbon::setTestNow. Deadlines in these namespaces read time(), so here it
// follows Carbon as it follows the wall clock in production. Load before the extension runs any of their code.
namespace Paymenter\Extensions\Gateways\AeStripe\Cards {
    function time(): int { return \Illuminate\Support\Carbon::now()->getTimestamp(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Notices {
    function time(): int { return \Illuminate\Support\Carbon::now()->getTimestamp(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Payments {
    function time(): int { return \Illuminate\Support\Carbon::now()->getTimestamp(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Receipts {
    function time(): int { return \Illuminate\Support\Carbon::now()->getTimestamp(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Stripe {
    function time(): int { return \Illuminate\Support\Carbon::now()->getTimestamp(); }
}
