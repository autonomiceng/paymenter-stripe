<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Issuing;

/**
 * Class CardDetails.
 *
 * @property string $id
 * @property string $object
 * @property Card $card
 * @property string $cvc
 * @property int $exp_month
 * @property int $exp_year
 * @property string $number
 */
class CardDetails extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiResource
{
    const OBJECT_NAME = 'issuing.card_details';
}
