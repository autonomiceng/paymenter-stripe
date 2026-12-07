<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoice_transactions') && DB::table('invoice_transactions')
            ->join('extensions', 'extensions.id', '=', 'invoice_transactions.gateway_id')
            ->where('extensions.extension', 'AeStripe')->where('invoice_transactions.transaction_id', 'like', 'ae-return-%')
            ->where('invoice_transactions.status', 'succeeded')->where('invoice_transactions.amount', '<', 0)
            ->where('invoice_transactions.is_credit_transaction', false)->exists()) {
            throw new RuntimeException('Earlier AE Stripe cash refunds require a rebuild or accounting conversion before upgrading.');
        }
        if (!Schema::hasColumn('ae_stripe_receipt_entries', 'cash_status')) Schema::table('ae_stripe_receipt_entries',
            fn (Blueprint $table) => $table->string('cash_status', 10)->nullable());
    }

    public function down(): void
    {
        Schema::table('ae_stripe_receipt_entries', fn (Blueprint $table) => $table->dropColumn('cash_status'));
    }
};
