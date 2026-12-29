<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
namespace Paymenter\Extensions\Gateways\AeStripe\Tests;

use App\Models\InvoiceTransaction;
use Paymenter\Extensions\Gateways\AeStripe\Payments\AttemptState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Gateways\AeStripe\{AeStripe, StripeRequest, TransactionMethods};

if (!class_exists(TransactionMethods::class)) require_once dirname(__DIR__, 2) . '/extension/AeStripe/TransactionMethods.php';

/**
 * Test fixture adapter for consumer tests. Load it explicitly from the pinned extension source, never from the
 * extension package. Consumers seed and inspect extension state through it and the published classes (AeStripe,
 * ReceiptPresence, TransactionMethods), never through the extension's tables or internal classes, so a storage
 * change here updates this adapter instead of every consumer.
 */
final class ConsumerFixtures
{
    private const METHODS = 'ae_stripe_transaction_methods';
    private const TABLES_MIGRATION = '2026_12_11_000001_create_ae_stripe_tables';

    public static function attemptStates(): array
    {
        return array_column(AttemptState::cases(), 'value');
    }

    public static function setAttempt(int $invoiceId, string $state, bool $sent, int $ageSeconds = 0): void
    {
        DB::table('ae_stripe_attempts')->where('invoice_id', $invoiceId)->update([
            'state' => $state, 'step' => $sent ? 1 : null, 'sent_at' => $sent ? time() - $ageSeconds : null,
        ]);
    }

    public static function attemptState(int $invoiceId): ?string
    {
        return DB::table('ae_stripe_attempts')->where('invoice_id', $invoiceId)->value('state');
    }

    /** Transaction method storage alone, for a consumer that fakes the gateway instead of installing it. */
    public static function installTransactionMethods(): void
    {
        require_once dirname(__DIR__, 2) . '/extension/AeStripe/Payments/Rules.php';
        if (Schema::hasTable(self::METHODS)) return;
        (require dirname(__DIR__, 2) . '/extension/AeStripe/database/migrations/' . self::TABLES_MIGRATION . '.php')->createTransactionMethods();
        (require dirname(__DIR__, 2) . '/extension/AeStripe/database/migrations/2026_12_27_000004_add_staff_failure_to_ae_stripe_transaction_methods.php')->up();
        (require dirname(__DIR__, 2) . '/extension/AeStripe/database/migrations/2026_12_27_000005_add_checked_charge_to_ae_stripe_transaction_methods.php')->up();
    }

    /**
     * The method a payment used, as settlement records it: an empty label is a failure with no known method, and the
     * reason belongs to failed payments. A null label removes the record.
     */
    public static function recordTransactionMethod(InvoiceTransaction $transaction, ?string $label, ?string $failureReason = null, ?string $staffFailure = null): void
    {
        $key = ['invoice_transaction_id' => $transaction->getKey()];
        if ($label === null) { DB::table(self::METHODS)->where($key)->delete(); return; }
        DB::table(self::METHODS)->updateOrInsert($key, ['label' => $label, 'failure_reason' => $failureReason, 'staff_failure' => $staffFailure]);
    }

    /** A webhook request at this extension's Stripe API version, signed with the gateway's webhook secret. */
    public static function signedEvent(string $type, array|object $object, #[\SensitiveParameter] string $webhookSecret, ?int $time = null, ?string $id = null): Request
    {
        $body = json_encode(($id === null ? [] : ['id' => $id]) + ['api_version' => StripeRequest::API_VERSION, 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
        $time ??= time();
        return Request::create(AeStripe::WEBHOOK_PATH, 'POST', [], [], [],
            ['HTTP_STRIPE_SIGNATURE' => 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, $webhookSecret)], $body);
    }

    /**
     * Compare all receipts and their entries for an invoice before and after a consumer test's action.
     * The digest is only for equality within the pinned fixture, not a public storage format.
     */
    public static function invoiceStateDigest(int $invoiceId): string
    {
        $receipts = DB::table('ae_stripe_receipts')->where('invoice_id', $invoiceId)
            ->orderBy('intent_id')->get();
        $entries = DB::table('ae_stripe_receipt_entries')
            ->whereIn('payment_intent_id', $receipts->pluck('intent_id'))
            ->orderBy('payment_intent_id')->orderBy('kind')->orderBy('allocation_key')->get();

        return hash('sha256', json_encode([$receipts->all(), $entries->all()], JSON_THROW_ON_ERROR));
    }

    /** Runs work while the receipt ledger is unreadable, then restores it, so a consumer can prove it refuses. */
    public static function withoutReceiptLedger(callable $work): mixed
    {
        Schema::rename('ae_stripe_receipts', 'ae_stripe_receipts_unreadable');
        try { return $work(); }
        finally { Schema::rename('ae_stripe_receipts_unreadable', 'ae_stripe_receipts'); }
    }
}
