<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Reporting;

/**
 * @phpstan-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 *
 * @psalm-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 */
class ReportRunService extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AbstractService
{
    /**
     * Returns a list of Report Runs, with the most recent appearing first.
     *
     * @param null|array{created?: array{gt?: int, gte?: int, lt?: int, lte?: int}|int, ending_before?: string, expand?: string[], limit?: int, starting_after?: string} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Collection<\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Reporting\ReportRun>
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function all(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->requestCollection('get', '/v1/reporting/report_runs', $params, $opts);
    }

    /**
     * Creates a new object and begin running the report. (Certain report types require
     * a <a href="https://stripe.com/docs/keys#test-live-modes">live-mode API key</a>.).
     *
     * @param null|array{expand?: string[], parameters?: array{columns?: string[], connected_account?: string, currency?: string, interval_end?: int, interval_start?: int, payout?: string, reporting_category?: string, tax_invoice_month?: string, timezone?: string}, report_type: string} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Reporting\ReportRun
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function create(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('post', '/v1/reporting/report_runs', $params, $opts);
    }

    /**
     * Retrieves the details of an existing Report Run.
     *
     * @param string $id
     * @param null|array{expand?: string[]} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Reporting\ReportRun
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function retrieve(
        $id,
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('get', $this->buildPath('/v1/reporting/report_runs/%s', $id), $params, $opts);
    }
}
