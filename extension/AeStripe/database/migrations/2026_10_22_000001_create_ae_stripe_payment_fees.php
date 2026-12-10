<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        try {
            Schema::create('ae_stripe_payment_fees', function (Blueprint $table) {
                // A row is a fee not yet on the native transaction; recording or review deletes it.
                $table->string('payment_intent_id')->primary();
                $table->unsignedBigInteger('created_at');
            });
        } catch (\Throwable $error) {
            if (!Schema::hasTable('ae_stripe_payment_fees')) throw $error;
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ae_stripe_payment_fees');
    }
};
