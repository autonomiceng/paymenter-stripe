<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

/**
 * A store keeps the tables its first release created: a create migration it has already run never runs again. This
 * brings each earlier shape to the one a new store gets. Every step checks the shape first, so a new store, a second
 * run and a run after an interrupted one change nothing more. It never refuses: an invoice whose stored records today's
 * code cannot prove is held where money would move, with its reason. Old receipt_returns and settlements stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Until Dec 10 a fee row also kept a finished fee: completed is on its native transaction, review went to staff.
        // A row is now a pending fee only, so those go; a pending row keeps its PaymentIntent and first-seen time.
        if (Schema::hasColumn('ae_stripe_payment_fees', 'state')) DB::table('ae_stripe_payment_fees')->where('state', '!=', 'pending')->delete();
        $this->drop('ae_stripe_payment_fees', ['invoice_id', 'charge_id', 'balance_transaction_id', 'state', 'attempts', 'last_error']);
        if (!Schema::hasColumn('ae_stripe_transaction_methods', 'failure_reason')) Schema::table('ae_stripe_transaction_methods',
            fn (Blueprint $table) => $table->string('failure_reason')->nullable());
        // Returns recorded before Dec 7 never said whether the refund settled, so their cash status stays unknown.
        if (!Schema::hasColumn('ae_stripe_receipt_entries', 'cash_status')) Schema::table('ae_stripe_receipt_entries',
            fn (Blueprint $table) => $table->string('cash_status', 10)->nullable());
        // Until Dec 10 a refund event on a refunded return set recheck and a due time before the read it needed. That read is
        // still owed: the return waits in review, due as it was, so the ledger holds its invoice and the next pass reads it.
        if (Schema::hasColumn('ae_stripe_receipt_entries', 'recheck')) DB::table('ae_stripe_receipt_entries')->where('kind', 'allocation')
            ->where('state', 'refunded')->where('recheck', true)->whereNotNull('due_at')->update(['state' => 'review']);
        $this->drop('ae_stripe_receipt_entries', ['return_key', 'recheck', 'recheck_generation']);
        if (Schema::hasColumn('ae_stripe_receipts', 'currency')) $this->bindReceipts();
        $this->drop('ae_stripe_receipts', ['currency', 'charge_id']);
    }

    /** A receipt from Dec 4 to 9 kept Stripe's lowercase currency; it gets the native code and the keys a new store has. */
    private function bindReceipts(): void
    {
        if (!Schema::hasColumn('ae_stripe_receipts', 'currency_code')) Schema::table('ae_stripe_receipts',
            fn (Blueprint $table) => $table->string('currency_code', 3)->nullable());
        // The invoice's code as stored (a native code may be lowercase) when its invoice and owner still match the receipt;
        // otherwise the receipt's own currency in capitals, and the keys below are not added.
        foreach (DB::table('ae_stripe_receipts')->whereNull('currency_code')->lazyById(1000, 'intent_id') as $receipt) {
            $code = DB::table('invoices')->where('id', $receipt->invoice_id)->where('user_id', $receipt->user_id)->value('currency_code');
            DB::table('ae_stripe_receipts')->where('intent_id', $receipt->intent_id)
                ->update(['currency_code' => strcasecmp((string) $code, $receipt->currency) === 0 ? $code : strtoupper($receipt->currency)]);
        }
        if (collect(Schema::getColumns('ae_stripe_receipts'))->firstWhere('name', 'currency_code')['nullable']) Schema::table('ae_stripe_receipts',
            fn (Blueprint $table) => $table->string('currency_code', 3)->nullable(false)->change());
        if (!Schema::hasIndex('invoices', 'ae_stripe_invoice_binding')) Schema::table('invoices',
            fn (Blueprint $table) => $table->unique(['id', 'user_id', 'currency_code'], 'ae_stripe_invoice_binding'));
        if (!Schema::hasIndex('invoice_transactions', 'ae_stripe_receipt_identity')) Schema::table('invoice_transactions',
            fn (Blueprint $table) => $table->index('transaction_id', 'ae_stripe_receipt_identity'));
        // Before the keys staff could delete or change a paid invoice. Such a receipt cannot take them, so none are added;
        // the ledger holds its invoice ("The original payment is missing or does not match the invoice").
        $bound = !DB::table('ae_stripe_receipts as receipt')->whereNotExists(fn ($invoice) => $invoice->from('invoices')
            ->join('currencies', 'currencies.code', '=', 'invoices.currency_code')->whereColumn('invoices.id', 'receipt.invoice_id')
            ->whereColumn('invoices.user_id', 'receipt.user_id')->whereColumn('invoices.currency_code', 'receipt.currency_code'))->exists();
        foreach ([[['invoice_id', 'user_id', 'currency_code'], ['id', 'user_id', 'currency_code'], 'invoices'], [['user_id'], ['id'], 'users'],
            [['currency_code'], ['code'], 'currencies']] as [$columns, $references, $parent]) {
            if ($bound && !Schema::hasForeignKey('ae_stripe_receipts', $columns)) Schema::table('ae_stripe_receipts', fn (Blueprint $table) =>
                $table->foreign($columns)->references($references)->on($parent)->restrictOnUpdate()->restrictOnDelete());
        }
    }

    /** Drops the columns nothing reads any more, after the indexes on them (SQLite cannot drop an indexed column). */
    private function drop(string $table, array $columns): void
    {
        $columns = array_values(array_filter($columns, fn ($column) => Schema::hasColumn($table, $column)));
        foreach (Schema::getIndexes($table) as $index) if (!$index['primary'] && array_intersect($index['columns'], $columns)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($index['name']));
        }
        if ($columns) Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($columns));
    }

    public function down(): void
    {
        // One way: dropped columns and finished fee rows are not written back.
    }
};
