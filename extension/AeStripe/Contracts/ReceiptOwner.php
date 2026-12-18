<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Contracts;

use App\Models\{Invoice, User};

/** Configured owner commands used by receipt and renewal consumers. */
interface ReceiptOwner
{
    public function autoPayDefault(User $user): ?array;
    public function autoPayGeneration(User $user): int;
    public function withReceiptScope(int $ownerId, callable $callback): mixed;
    public function allocateReceiptReturn(Invoice $invoice, string $paymentIntentId, string $allocationKey, int $amountMinor): array;
    public function refundPayment(Invoice $invoice, int $transactionId, string $key, int $minor, string $reason): array;
    /** Each receipt includes cash_notes_minor, the total of its linked active credit notes on this invoice in minor units. */
    public function receiptPostingFacts(Invoice $invoice, bool $locked = false): array;
    public function receiptLedger(Invoice $invoice): array;
    public function receiptLedgerProjection(Invoice $invoice): array;
    public function receiptReversalProjection(Invoice $invoice, string $paymentIntentId): array;
    public function lostDisputes(int $afterAt, string $afterKey, int $limit): array;
    public function accountDisputes(User $user): array;
    public function invoiceReversalSummary(Invoice $invoice): array;
    public function cancelInvoicePayments($invoice): bool;
    public function invoicePaymentOpen(Invoice $invoice): bool;
    public function chargeDomainsRenewal(Invoice $invoice): bool;
}
