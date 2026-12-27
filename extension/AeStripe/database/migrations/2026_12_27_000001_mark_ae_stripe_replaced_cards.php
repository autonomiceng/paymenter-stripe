<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ae_stripe_card_methods', function (Blueprint $table) {
            $table->unsignedBigInteger('replaced_by')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('ae_stripe_card_methods', function (Blueprint $table) {
            $table->dropIndex(['replaced_by']);
            $table->dropColumn('replaced_by');
        });
    }
};
