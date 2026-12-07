<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration
{
    public function up(): void
    {
        // The old ledger does not prove native cash outcomes, even for unsent or pending returns.
        if (DB::table('ae_stripe_receipt_entries')->exists() || (Schema::hasTable('invoice_transactions') && DB::table('invoice_transactions')
            ->join('extensions', 'extensions.id', '=', 'invoice_transactions.gateway_id')
            ->where('extensions.extension', 'AeStripe')->where(fn ($query) => $query
                ->where('invoice_transactions.amount', '<', 0)->orWhere('invoice_transactions.refunded_amount', '!=', 0))
            ->exists())) {
            throw new RuntimeException('Earlier AE Stripe returns, refunds or disputes require a rebuild or accounting conversion before upgrading.');
        }
        if (!Schema::hasColumn('ae_stripe_receipt_entries', 'cash_status')) Schema::table('ae_stripe_receipt_entries',
            fn (Blueprint $table) => $table->string('cash_status', 10)->nullable());
    }

    public function down(): void
    {
        Schema::table('ae_stripe_receipt_entries', fn (Blueprint $table) => $table->dropColumn('cash_status'));
    }
};
