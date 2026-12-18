<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception;

/**
 * UnknownApiErrorException is thrown when the client library receives an
 * error from the API it doesn't know about. Receiving this error usually
 * means that your client library is outdated and should be upgraded.
 */
class UnknownApiErrorException extends ApiErrorException {}
