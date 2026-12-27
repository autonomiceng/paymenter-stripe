<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ae_stripe_payment_fees', function (Blueprint $table) {
            $table->unsignedBigInteger('due_at')->default(0)->index();
        });
    }

    public function down(): void
    {
        Schema::table('ae_stripe_payment_fees', function (Blueprint $table) {
            $table->dropIndex(['due_at']);
            $table->dropColumn('due_at');
        });
    }
};
