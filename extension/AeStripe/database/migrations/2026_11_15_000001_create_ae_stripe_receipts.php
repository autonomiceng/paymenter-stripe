<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ae_stripe_receipts')) {
            // A receipt stays bound to its invoice, owner and native currency code, not Stripe's lowercase denomination.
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
                $table->string('subscription_invoice_id')->nullable();
                // Declared before the foreign keys' indexes: MariaDB then reads an invoice's receipts in intent order through it,
                // instead of scanning and locking every receipt (two settlements of different invoices would queue).
                $table->index('invoice_id');
                $table->foreign(['invoice_id', 'user_id', 'currency_code'])->references(['id', 'user_id', 'currency_code'])->on('invoices')
                    ->restrictOnUpdate()->restrictOnDelete();
                $table->foreign(['user_id'])->references(['id'])->on('users')->restrictOnUpdate()->restrictOnDelete();
                $table->foreign(['currency_code'])->references(['code'])->on('currencies')->restrictOnUpdate()->restrictOnDelete();
            });
        }
        if (!Schema::hasTable('ae_stripe_receipt_entries')) Schema::create('ae_stripe_receipt_entries', function (Blueprint $table) {
            $table->string('payment_intent_id');
            $table->string('kind', 10);
            $table->string('allocation_key', 180);
            $table->primary(['payment_intent_id', 'kind', 'allocation_key'], 'ae_stripe_receipt_entry');
            $table->unsignedBigInteger('amount_minor');
            $table->string('state', 16);
            $table->string('refund_id')->nullable();
            $table->string('cash_status', 10)->nullable();
            $table->unsignedBigInteger('provider_created_at')->nullable();
            $table->unsignedBigInteger('credit_id')->nullable();
            $table->unsignedBigInteger('sent_at')->nullable();
            $table->unsignedBigInteger('due_at')->nullable()->index();
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('updated_at');
            $table->index(['kind', 'state', 'updated_at'], 'ae_stripe_receipt_observation');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ae_stripe_receipt_entries');
        Schema::dropIfExists('ae_stripe_receipts');
        Schema::table('invoices', fn (Blueprint $table) => $table->dropUnique('ae_stripe_invoice_binding'));
        Schema::table('invoice_transactions', fn (Blueprint $table) => $table->dropIndex('ae_stripe_receipt_identity'));
    }
};
