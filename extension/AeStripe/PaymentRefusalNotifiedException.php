<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

// This command's refusal already has a linked customer notice.
final class PaymentRefusalNotifiedException extends \App\Exceptions\DisplayException {}
