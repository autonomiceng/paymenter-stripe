<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ae_stripe_receipts')) Schema::create('ae_stripe_receipts', function (Blueprint $table) {
            $table->string('intent_id')->primary();
            $table->string('charge_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->index();
            $table->unsignedBigInteger('user_id');
            $table->string('customer')->nullable();
            $table->string('currency', 3);
            $table->unsignedBigInteger('received_minor');
            $table->boolean('closed_invoice')->default(false);
            $table->string('subscription_invoice_id')->nullable();
        });
        if (!Schema::hasTable('ae_stripe_receipt_entries')) Schema::create('ae_stripe_receipt_entries', function (Blueprint $table) {
            $table->string('payment_intent_id');
            $table->string('kind', 10);
            $table->string('allocation_key', 180);
            $table->primary(['payment_intent_id', 'kind', 'allocation_key'], 'ae_stripe_receipt_entry');
            $table->unsignedBigInteger('amount_minor');
            $table->string('state', 16);
            $table->string('refund_id')->nullable();
            $table->unsignedBigInteger('provider_created_at')->nullable();
            $table->string('return_key', 74)->nullable()->unique();
            $table->unsignedBigInteger('credit_id')->nullable();
            $table->unsignedBigInteger('sent_at')->nullable();
            $table->unsignedBigInteger('due_at')->nullable()->index();
            $table->unsignedBigInteger('recheck_generation')->default(0);
            $table->boolean('recheck')->default(false);
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('updated_at');
            $table->index(['kind', 'state', 'updated_at'], 'ae_stripe_receipt_observation');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ae_stripe_receipt_entries');
        Schema::dropIfExists('ae_stripe_receipts');
    }
};
