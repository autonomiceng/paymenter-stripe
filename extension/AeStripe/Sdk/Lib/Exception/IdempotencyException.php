<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception;

/**
 * IdempotencyException is thrown in cases where an idempotency key was used
 * improperly.
 */
class IdempotencyException extends ApiErrorException {}
