<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When a scheduled run last tried the row, 0 for never: the longest untried goes first. */
return new class extends Migration
{
    private const TABLES = ['ae_stripe_attempts', 'ae_stripe_renewals', 'ae_stripe_card_methods'];

    public function up(): void
    {
        foreach (self::TABLES as $table) Schema::table($table, fn (Blueprint $table) => $table->unsignedBigInteger('tried_at')->default(0));
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) Schema::table($table, fn (Blueprint $table) => $table->dropColumn('tried_at'));
    }
};
