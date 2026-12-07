<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('ae_stripe_receipts', 'currency_code')) {
            Schema::table('ae_stripe_receipts', fn (Blueprint $table) => $table->string('currency_code', 3)->nullable());
        }
        if (!Schema::hasForeignKey('ae_stripe_receipts', ['invoice_id', 'user_id', 'currency_code'])) {
            // Preserve the native code, not Stripe's lowercase denomination.
            $headers = DB::table('ae_stripe_receipts');
            if ($headers->exists()) foreach ($headers->lazyById(1000, 'intent_id') as $receipt) {
                $invoice = DB::table('invoices')->where('id', $receipt->invoice_id)->first();
                if (!$invoice || (int) $invoice->user_id !== (int) $receipt->user_id
                    || strtolower($invoice->currency_code) !== $receipt->currency
                    || !DB::table('currencies')->where('code', $invoice->currency_code)->exists()) {
                    throw new RuntimeException('Restore the original receipt invoice, owner and currency before upgrading.');
                }
                DB::table('ae_stripe_receipts')->where('intent_id', $receipt->intent_id)->update(['currency_code' => $invoice->currency_code]);
            }
            Schema::table('ae_stripe_receipts', fn (Blueprint $table) => $table->string('currency_code', 3)->nullable(false)->change());
        }
        if (!Schema::hasIndex('invoices', 'ae_stripe_invoice_binding')) {
            Schema::table('invoices', fn (Blueprint $table) => $table->unique(['id', 'user_id', 'currency_code'], 'ae_stripe_invoice_binding'));
        }
        if (!Schema::hasIndex('invoice_transactions', 'ae_stripe_receipt_identity')) Schema::table('invoice_transactions', fn (Blueprint $table) => $table->index('transaction_id', 'ae_stripe_receipt_identity'));
        $keys = [
            [['invoice_id', 'user_id', 'currency_code'], ['id', 'user_id', 'currency_code'], 'invoices'],
            [['user_id'], ['id'], 'users'],
            [['currency_code'], ['code'], 'currencies'],
        ];
        foreach ($keys as [$columns, $references, $parent]) {
            if (!Schema::hasForeignKey('ae_stripe_receipts', $columns)) {
                Schema::table('ae_stripe_receipts', fn (Blueprint $table) =>
                    $table->foreign($columns)->references($references)->on($parent)->restrictOnUpdate()->restrictOnDelete());
            }
        }
    }

    public function down(): void
    {
        Schema::table('ae_stripe_receipts', function (Blueprint $table) {
            $table->dropForeign(['currency_code']);
            $table->dropForeign(['user_id']);
            $table->dropForeign(['invoice_id', 'user_id', 'currency_code']);
        });
        Schema::table('ae_stripe_receipts', fn (Blueprint $table) => $table->dropColumn('currency_code'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropUnique('ae_stripe_invoice_binding'));
        Schema::table('invoice_transactions', fn (Blueprint $table) => $table->dropIndex('ae_stripe_receipt_identity'));
    }
};
