<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ae_stripe_transaction_methods', fn (Blueprint $table) => $table->string('staff_failure')->nullable());
    }

    public function down(): void
    {
        Schema::table('ae_stripe_transaction_methods', fn (Blueprint $table) => $table->dropColumn('staff_failure'));
    }
};
