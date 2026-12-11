<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Other extensions read this migration's name as the sign that this gateway is installed (ReceiptPresence::INSTALL_MIGRATION).
return new class extends Migration
{
    public function up(): void
    {
        // Payments/Fees.php: a row is a fee not yet on the native transaction; recording or review deletes it.
        Schema::create('ae_stripe_payment_fees', function (Blueprint $table) {
            $table->string('payment_intent_id')->primary();
            $table->unsignedBigInteger('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ae_stripe_payment_fees');
    }
};
