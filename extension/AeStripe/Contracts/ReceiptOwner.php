<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Contracts;

use App\Models\{Invoice, User};

/** Configured owner commands used by receipt and renewal consumers. */
interface ReceiptOwner
{
    public function autoPayDefault(User $user, bool $lock = false): ?array;
    public function autoPayGeneration(User $user, bool $lock = false): int;
    public function prepareReceiptReturn(Invoice $invoice, string $paymentIntentId): ?array;
    public function withReceiptScope(int $ownerId, callable $callback): mixed;
    public function allocateReceiptReturn(Invoice $invoice, string $paymentIntentId, string $allocationKey, int $amountMinor, ?array $preparedReceipt = null): array;
    public function receiptPostingFacts(Invoice $invoice, bool $locked = false): array;
    public function receiptLedger(Invoice $invoice): array;
    public function receiptLedgerProjection(Invoice $invoice): array;
    public function receiptReversalProjection(Invoice $invoice, string $paymentIntentId): array;
    public function lostDisputes(int $afterAt, string $afterKey, int $limit): array;
    public function accountDisputes(User $user): array;
    public function cancelInvoicePayments($invoice, bool $forCredit = false, ?string $expectedAttemptKey = null, ?array $scan = null, bool $automated = false): bool;
    public function invoicePaymentOpen(Invoice $invoice): bool;
    public function chargeDomainsRenewal(Invoice $invoice): bool;
}
