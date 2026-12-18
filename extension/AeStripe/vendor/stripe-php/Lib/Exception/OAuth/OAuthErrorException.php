<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\OAuth;

/**
 * Implements properties and methods common to all (non-SPL) Stripe OAuth
 * exceptions.
 */
abstract class OAuthErrorException extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException
{
    protected function constructErrorObject()
    {
        if (null === $this->jsonBody) {
            return null;
        }

        return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\OAuthErrorObject::constructFrom($this->jsonBody);
    }
}
