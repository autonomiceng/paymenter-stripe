<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

// Stripe did not answer or refused this gateway's access. Pending, and the charge recovery scan stops for this run.
final class StripeUnavailableException extends PaymentPendingException {}
