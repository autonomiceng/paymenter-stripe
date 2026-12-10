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
