<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Stores created before this release have the column; nothing reads it, and a failed entry's state says the same.
    public function up(): void
    {
        if (Schema::hasColumn('ae_stripe_outbox', 'last_error')) Schema::table('ae_stripe_outbox', fn (Blueprint $table) => $table->dropColumn('last_error'));
    }

    public function down(): void
    {
        if (Schema::hasTable('ae_stripe_outbox') && !Schema::hasColumn('ae_stripe_outbox', 'last_error')) {
            Schema::table('ae_stripe_outbox', fn (Blueprint $table) => $table->string('last_error')->nullable());
        }
    }
};
