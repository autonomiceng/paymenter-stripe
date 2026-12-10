<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per invoice. No foreign key: the user property it replaces had none.
        if (!Schema::hasTable('ae_stripe_attempts')) Schema::create('ae_stripe_attempts', function (Blueprint $table) {
            $table->unsignedBigInteger('invoice_id')->primary();
            $table->unsignedBigInteger('user_id')->index();
            // The debit. A null state marks a row that is a renewal schedule only.
            $table->string('key', 64)->nullable();
            $table->string('state', 16)->nullable();
            $table->string('intent_id')->nullable()->unique();
            $table->unsignedTinyInteger('step')->nullable();
            $table->unsignedBigInteger('sent_at')->nullable();
            $table->string('card')->nullable();
            $table->string('customer')->nullable();
            $table->unsignedBigInteger('amount_minor')->nullable();
            $table->boolean('by_customer')->default(false);
            $table->boolean('needs_auto_pay')->default(false);
            $table->string('reason')->nullable();
            // The frozen Create and Confirm bodies, replayed as stored and never read for a decision.
            $table->text('request')->nullable();
            $table->unsignedBigInteger('created_at')->nullable();
            // The automatic renewal's schedule.
            $table->string('renewal', 16)->nullable();
            $table->unsignedTinyInteger('retries')->default(0);
            $table->date('cutoff')->nullable();
            $table->unsignedBigInteger('due_at')->nullable()->index();
            $table->unsignedBigInteger('agreement_id')->nullable();
            // Text keeps the frozen authority byte for byte: it is compared with the current answer as stored.
            $table->text('authority')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ae_stripe_attempts');
    }
};
