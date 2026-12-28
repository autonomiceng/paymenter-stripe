<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ae_stripe_transaction_methods', fn (Blueprint $table) => $table->char('checked_charge_sha256', 64)->nullable());
        // An old digest could mean the lookup failed. Keep the reason and allow a fresh check.
        DB::table('ae_stripe_transaction_methods')->where('staff_failure', 'like', '%:%')->eachById(function ($row) {
            DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $row->invoice_transaction_id)
                ->update(['staff_failure' => explode(':', $row->staff_failure, 2)[0]]);
        }, column: 'invoice_transaction_id');
    }

    public function down(): void
    {
        Schema::table('ae_stripe_transaction_methods', fn (Blueprint $table) => $table->dropColumn('checked_charge_sha256'));
    }
};
