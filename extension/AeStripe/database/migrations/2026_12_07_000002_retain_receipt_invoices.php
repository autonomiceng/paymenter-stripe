<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ae_stripe_receipts', fn (Blueprint $table) =>
            $table->foreign('invoice_id')->references('id')->on('invoices')->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::table('ae_stripe_receipts', fn (Blueprint $table) => $table->dropForeign(['invoice_id']));
    }
};
