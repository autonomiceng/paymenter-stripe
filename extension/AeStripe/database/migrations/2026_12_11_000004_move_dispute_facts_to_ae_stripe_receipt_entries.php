<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

/**
 * A dispute's facts move onto its ledger row: its Stripe id, cut from the ledger key here once, and its evidence due date
 * and bill, which were invoice properties named by the ledger key. Each property is copied onto its row as stored (a bill
 * stored empty, meaning none was needed, becomes 0) and deleted in one transaction. One whose row is missing, or whose
 * value this code never wrote, stays. It never refuses, and a second run finds nothing left to copy.
 */
return new class extends Migration
{
    private const COLUMNS = ['ae_stripe_dispute_bill:' => 'bill_invoice_id', 'ae_stripe_dispute_evidence_due:' => 'evidence_due_at'];

    public function up(): void
    {
        $entries = 'ae_stripe_receipt_entries';
        if (!Schema::hasColumn($entries, 'dispute_id')) Schema::table($entries, fn (Blueprint $table) => $table->string('dispute_id')->nullable());
        if (!Schema::hasColumn($entries, 'evidence_due_at')) Schema::table($entries, fn (Blueprint $table) => $table->unsignedBigInteger('evidence_due_at')->nullable());
        if (!Schema::hasColumn($entries, 'bill_invoice_id')) Schema::table($entries, fn (Blueprint $table) => $table->unsignedBigInteger('bill_invoice_id')->nullable());
        // A closed bill finds its dispute through this; an account's disputes use the kind and state index.
        if (!Schema::hasIndex($entries, 'ae_stripe_dispute_bill')) Schema::table($entries, fn (Blueprint $table) => $table->index('bill_invoice_id', 'ae_stripe_dispute_bill'));
        foreach (DB::table($entries)->where('kind', 'dispute')->get() as $row) {
            if (!isset($row->dispute_id) && str_starts_with($row->allocation_key, 'stripe:dispute:')) DB::table($entries)->where('payment_intent_id', $row->payment_intent_id)
                ->where('kind', 'dispute')->where('allocation_key', $row->allocation_key)->update(['dispute_id' => substr($row->allocation_key, strlen('stripe:dispute:'))]);
        }
        if (!Schema::hasTable('properties')) return;
        foreach (self::COLUMNS as $prefix => $column) {
            foreach (DB::table('properties')->where('model_type', 'App\\Models\\Invoice')->where('key', 'like', $prefix . '%')->orderBy('id')->get() as $property) {
                $value = match (true) {
                    $column === 'bill_invoice_id' && $property->value === '' => 0,
                    ctype_digit((string) $property->value) => (int) $property->value,
                    default => null,
                };
                // The like above also matches other keys.
                if ($value === null || !str_starts_with($property->key, $prefix)) continue;
                $row = DB::table($entries)->where('kind', 'dispute')->where('allocation_key', substr($property->key, strlen($prefix)))
                    ->whereIn('payment_intent_id', DB::table('ae_stripe_receipts')->where('invoice_id', $property->model_id)->select('intent_id'));
                if ((clone $row)->exists()) DB::transaction(function () use ($row, $column, $value, $property) {
                    $row->update([$column => $value]);
                    DB::table('properties')->where('id', $property->id)->delete();
                });
            }
        }
    }

    public function down(): void
    {
        // One way: copied properties are not written back.
    }
};
