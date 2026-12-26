<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Every table of this gateway except the payment fees, whose migration marks the install. Each comment names the owner.
return new class extends Migration
{
    public function up(): void
    {
        // Payments/Attempt.php: one debit per invoice.
        Schema::create('ae_stripe_attempts', function (Blueprint $table) {
            $table->unsignedBigInteger('invoice_id')->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('key', 64);
            $table->string('state', 16);
            $table->string('intent_id')->nullable()->unique();
            $table->unsignedTinyInteger('step')->nullable();
            $table->unsignedBigInteger('sent_at')->nullable();
            $table->string('card')->nullable();
            $table->string('customer')->nullable();
            $table->unsignedBigInteger('amount_minor')->nullable();
            $table->boolean('by_customer')->default(false);
            $table->boolean('needs_auto_pay')->default(false);
            $table->string('reason')->nullable();
            // The frozen Create and Confirm bodies, replayed as stored and never read for a decision.
            $table->text('request');
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('agreement_id')->nullable();
        });

        // Payments/Attempt.php: the automatic renewal schedule survives individual debits.
        Schema::create('ae_stripe_renewals', function (Blueprint $table) {
            $table->unsignedBigInteger('invoice_id')->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('state', 16);
            $table->unsignedTinyInteger('retries')->default(0);
            $table->date('cutoff');
            $table->unsignedBigInteger('due_at')->nullable()->index();
            $table->unsignedBigInteger('agreement_id');
            // Text keeps the frozen authority byte for byte: it is compared with the current answer as stored.
            $table->text('authority');
        });

        // Payments/Reviews.php: funds under review or already accounted for by staff.
        Schema::create('ae_stripe_payment_reviews', function (Blueprint $table) {
            $table->string('intent_id')->primary();
            $table->unsignedBigInteger('invoice_id');
            $table->string('reason');
            $table->unsignedBigInteger('accounted_at')->nullable();
            $table->unsignedBigInteger('created_at');
        });

        // Receipts/Ledger.php: a receipt stays bound to its invoice, owner and native currency code, not Stripe's
        // lowercase denomination. The two native keys serve that binding and the lookup of a payment's receipt.
        Schema::table('invoices', fn (Blueprint $table) => $table->unique(['id', 'user_id', 'currency_code'], 'ae_stripe_invoice_binding'));
        Schema::table('invoice_transactions', fn (Blueprint $table) => $table->index('transaction_id', 'ae_stripe_receipt_identity'));
        Schema::create('ae_stripe_receipts', function (Blueprint $table) {
            $table->string('intent_id')->primary();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('user_id');
            $table->string('customer')->nullable();
            $table->string('currency_code', 3);
            $table->unsignedBigInteger('received_minor');
            $table->boolean('closed_invoice')->default(false);
            // Declared before the foreign keys' indexes: MariaDB then reads an invoice's receipts in intent order through it,
            // instead of scanning and locking every receipt (two settlements of different invoices would queue).
            $table->index('invoice_id');
            $table->foreign(['invoice_id', 'user_id', 'currency_code'])->references(['id', 'user_id', 'currency_code'])->on('invoices')
                ->restrictOnUpdate()->restrictOnDelete();
            $table->foreign(['user_id'])->references(['id'])->on('users')->restrictOnUpdate()->restrictOnDelete();
            $table->foreign(['currency_code'])->references(['code'])->on('currencies')->restrictOnUpdate()->restrictOnDelete();
        });

        // Receipts/Ledger.php: each receipt's allocations, returns and disputes. Receipts/Disputes.php owns the dispute columns.
        Schema::create('ae_stripe_receipt_entries', function (Blueprint $table) {
            $table->string('payment_intent_id');
            $table->string('kind', 10);
            $table->string('allocation_key', 180);
            $table->primary(['payment_intent_id', 'kind', 'allocation_key'], 'ae_stripe_receipt_entry');
            $table->foreign('payment_intent_id')->references('intent_id')->on('ae_stripe_receipts')
                ->restrictOnUpdate()->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->string('state', 16);
            $table->string('refund_id')->nullable();
            $table->string('cash_status', 10)->nullable();
            $table->unsignedBigInteger('provider_created_at')->nullable();
            $table->unsignedBigInteger('credit_id')->nullable();
            $table->unsignedBigInteger('note_id')->nullable();
            $table->unsignedBigInteger('sent_at')->nullable();
            $table->unsignedBigInteger('due_at')->nullable()->index();
            $table->text('reason')->nullable();
            $table->string('dispute_id')->nullable();
            $table->string('dispute_reason')->nullable();
            $table->unsignedBigInteger('evidence_due_at')->nullable();
            $table->unsignedBigInteger('bill_invoice_id')->nullable();
            $table->unsignedBigInteger('fee_minor')->nullable();
            $table->char('resolved_key', 64)->nullable();
            $table->char('notice_key', 64)->nullable();
            $table->unsignedBigInteger('updated_at');
            $table->index(['kind', 'state', 'updated_at'], 'ae_stripe_receipt_observation');
            // A closed bill finds its dispute through this; an account's disputes use the index above.
            $table->index('bill_invoice_id', 'ae_stripe_dispute_bill');
        });

        // Cards/Saves.php: one acceptance per source and incoming copy, retained even after user deletion.
        Schema::create('ae_stripe_card_saves', function (Blueprint $table) {
            $table->collation = 'utf8mb4_bin';
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('source');
            $table->string('incoming');
            $table->string('consent_version', 40)->nullable();
            // The staff member who agreed to the save while acting as the customer.
            $table->unsignedBigInteger('consent_staff_id')->nullable();
            $table->unsignedBigInteger('accepted_at');
            $table->string('kept')->nullable();
            $table->text('message')->nullable();
            $table->boolean('retired')->default(false);
            $table->boolean('notice_consumed')->default(false);
            $table->unique(['user_id', 'source', 'incoming'], 'ae_stripe_save_source');
            $table->index(['user_id', 'incoming'], 'ae_stripe_save_incoming');
            $table->index(['user_id', 'kept'], 'ae_stripe_save_kept');
        });

        // Cards/Index.php: current verification and availability of each copy.
        Schema::create('ae_stripe_card_methods', function (Blueprint $table) {
            $table->collation = 'utf8mb4_bin';
            $table->unsignedBigInteger('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->string('reference');
            $table->primary(['user_id', 'reference'], 'ae_stripe_method');
            $table->unsignedBigInteger('gateway_id');
            $table->string('customer');
            $table->char('identity', 64)->nullable();
            $table->unsignedBigInteger('save_id')->nullable();
            $table->foreign('save_id')->references('id')->on('ae_stripe_card_saves');
            $table->boolean('missing')->default(false);
            $table->string('removing')->nullable();
            $table->boolean('removed')->default(false);
            $table->char('version', 32);
        });

        // Cards/Index.php: the verified survivor of a duplicate, independent of its method record.
        Schema::create('ae_stripe_card_reservations', function (Blueprint $table) {
            $table->collation = 'utf8mb4_bin';
            $table->unsignedBigInteger('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->string('reference');
            $table->primary(['user_id', 'reference'], 'ae_stripe_reservation');
            $table->unsignedBigInteger('gateway_id');
            $table->string('customer');
            $table->string('kept');
        });

        // Cards/Removal.php: original authorization and confirmed outcome for each member of a removal.
        Schema::create('ae_stripe_card_removals', function (Blueprint $table) {
            $table->collation = 'utf8mb4_bin';
            $table->unsignedBigInteger('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->string('clicked');
            $table->string('reference');
            $table->primary(['user_id', 'clicked', 'reference'], 'ae_stripe_removal');
            $table->unsignedBigInteger('gateway_id');
            $table->string('customer');
            $table->unsignedBigInteger('agreement_id')->nullable();
            $table->boolean('detached')->default(false);
        });

        // Stripe/Claim.php: one outstanding creation request of each kind per user.
        Schema::create('ae_stripe_customer_claims', function (Blueprint $table) {
            $table->collation = 'utf8mb4_bin';
            $table->unsignedBigInteger('user_id')->primary();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->string('key');
            $table->unsignedBigInteger('created');
            $table->string('previous')->nullable();
            $table->text('payload');
        });

        Schema::create('ae_stripe_setup_claims', function (Blueprint $table) {
            $table->collation = 'utf8mb4_bin';
            $table->unsignedBigInteger('user_id')->primary();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->string('key');
            $table->unsignedBigInteger('created');
            $table->char('digest', 64);
            $table->string('intent')->nullable();
        });

        // Cards/SavedNotices.php: the notice that a card saved while paying is ready, one per user and paying tab.
        Schema::create('ae_stripe_card_notices', function (Blueprint $table) {
            $table->collation = 'utf8mb4_bin';
            $table->id();
            // The token is the paying tab's address for its notice.
            $table->unsignedBigInteger('user_id');
            $table->char('token', 32);
            $table->unsignedBigInteger('invoice_id');
            $table->string('intent_id');
            // The card's save receipt, marked when the notice is shown or dropped so a replayed save cannot queue it again.
            $table->string('incoming')->nullable();
            $table->string('state', 16);
            $table->text('message')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('backoff')->default(0);
            $table->unsignedBigInteger('retry_at')->default(0);
            $table->unsignedBigInteger('created_at')->index();
            $table->unique(['user_id', 'token']);
            $table->index(['state', 'retry_at']);
        });

        // Notices/Outbox.php: one payment notice per event and recipient, delivered after commit.
        Schema::create('ae_stripe_outbox', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 120);
            $table->string('source', 255);
            $table->unsignedBigInteger('recipient_id');
            $table->json('payload');
            $table->string('state', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedBigInteger('next_at');
            $table->unsignedBigInteger('sent_at')->nullable();
            $table->unique(['kind', 'source', 'recipient_id']);
            $table->index(['state', 'next_at']);
        });

        // ExtensionLocks.php: one row per lock scope, locked for update while the scope is held.
        Schema::create('ae_stripe_locks', function (Blueprint $table) {
            $table->string('scope', 80)->primary();
        });

        // AutoPay/Account.php: a customer's Auto Pay. The card is their choice and, while consent is recorded, the card
        // Auto Pay charges. The consent columns are all set while Auto Pay is on for the account and all null while off.
        Schema::create('ae_stripe_auto_pay', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            // The choice count: every Off and every turn-on moves it, so a consent given before then cannot turn Auto Pay on.
            $table->unsignedInteger('generation')->default(0);
            $table->unsignedBigInteger('card_id')->nullable();
            $table->string('consent_version', 40)->nullable();
            $table->unsignedBigInteger('consented_at')->nullable();
            // The count when this consent was recorded. A turn-on with the same card moves the count, not the consent.
            $table->unsignedInteger('consent_generation')->nullable();
            // The staff member who took the consent on a phone call or gave it while acting as the customer, and the last one
            // who moved it to another card.
            $table->unsignedBigInteger('consent_staff_id')->nullable();
            $table->unsignedBigInteger('card_set_by')->nullable();
            $table->unsignedBigInteger('card_set_at')->nullable();
        });

        // AutoPay/Account.php: a new service that takes the account's Auto Pay card once it can bind.
        Schema::create('ae_stripe_auto_pay_pending', function (Blueprint $table) {
            $table->unsignedBigInteger('service_id')->primary();
            $table->foreign('service_id')->references('id')->on('services')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            // The consent it inherits, by that consent's choice count.
            $table->unsignedInteger('consent_generation');
        });

        // Receipts/Disputes.php: a service suspended while its customer's disputes hold it.
        Schema::create('ae_stripe_service_holds', function (Blueprint $table) {
            $table->unsignedBigInteger('service_id')->primary();
            $table->foreign('service_id')->references('id')->on('services')->cascadeOnDelete();
            $table->dateTime('held_at');
            // The service's paid-through date when the hold began; null when it had none.
            $table->dateTime('paid_through')->nullable();
        });

        // Move/Move.php: one row per move from the bundled Stripe gateway, kept for its follow-ups and its undo.
        Schema::create('ae_stripe_moves', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('fork_gateway_id');
            $table->json('bundled_gateway_ids');
            // Moved saved cards by the bundled gateway they belonged to, so undo returns each to its own row.
            $table->json('agreement_ids');
            $table->unsignedBigInteger('moved_by')->nullable();
            $table->unsignedBigInteger('moved_at');
            // Set once both follow-ups after commit succeed; until then, Move again repeats them.
            $table->unsignedBigInteger('finished_at')->nullable();
            $table->unsignedBigInteger('undone_at')->nullable();
        });

        $this->createTransactionMethods();
    }

    /**
     * Payments/Settlement.php records the method each payment used; TransactionMethods.php reads it. The consumer test
     * fixture runs this alone for consumers that fake the gateway.
     */
    public function createTransactionMethods(): void
    {
        Schema::create('ae_stripe_transaction_methods', function (Blueprint $table) {
            $table->unsignedBigInteger('invoice_transaction_id')->primary();
            $table->foreign('invoice_transaction_id')->references('id')->on('invoice_transactions')->cascadeOnDelete();
            $table->string('label');
            $table->string('failure_reason')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['ae_stripe_service_holds', 'ae_stripe_auto_pay_pending', 'ae_stripe_auto_pay'] as $table) Schema::dropIfExists($table);
        foreach (['ae_stripe_transaction_methods', 'ae_stripe_moves', 'ae_stripe_locks', 'ae_stripe_outbox', 'ae_stripe_card_notices',
            'ae_stripe_setup_claims', 'ae_stripe_customer_claims', 'ae_stripe_card_removals', 'ae_stripe_card_reservations',
            'ae_stripe_card_methods', 'ae_stripe_card_saves', 'ae_stripe_receipt_entries', 'ae_stripe_receipts', 'ae_stripe_payment_reviews', 'ae_stripe_renewals', 'ae_stripe_attempts'] as $table) Schema::dropIfExists($table);
        Schema::table('invoices', fn (Blueprint $table) => $table->dropUnique('ae_stripe_invoice_binding'));
        Schema::table('invoice_transactions', fn (Blueprint $table) => $table->dropIndex('ae_stripe_receipt_identity'));
    }
};
