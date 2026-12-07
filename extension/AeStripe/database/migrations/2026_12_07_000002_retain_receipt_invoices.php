<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Native user deletion sets invoices.user_id to null rather than deleting the invoice.
        foreach (['invoice_id' => 'invoices', 'user_id' => 'users'] as $column => $parent) {
            if (!Schema::hasForeignKey('ae_stripe_receipts', [$column])) {
                Schema::table('ae_stripe_receipts', fn (Blueprint $table) =>
                    $table->foreign($column)->references('id')->on($parent)->restrictOnDelete());
            }
        }
    }

    public function down(): void
    {
        Schema::table('ae_stripe_receipts', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['invoice_id']);
        });
    }
};
