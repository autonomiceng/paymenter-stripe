<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Of a dispute: when Stripe was asked for the answer it holds, in epoch microseconds.
        Schema::table('ae_stripe_receipt_entries', fn (Blueprint $table) => $table->unsignedBigInteger('asked_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('ae_stripe_receipt_entries', fn (Blueprint $table) => $table->dropColumn('asked_at'));
    }
};
