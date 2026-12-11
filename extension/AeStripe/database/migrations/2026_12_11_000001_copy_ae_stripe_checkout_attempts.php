<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

/**
 * Earlier versions kept an invoice's debit, and before that its renewal schedule, in the user property
 * ae_stripe_checkout_<invoice id>. This copies each one into its ae_stripe_attempts row in the state the current code
 * holds for it, then deletes the property. It also adds the debit columns to a table created before they existed.
 */
return new class extends Migration
{
    private const TABLE = 'ae_stripe_attempts';
    /** The refusal the current code gives an automatic renewal without authority (Commands::AUTO_PAY_STOPPED). */
    private const AUTO_PAY_STOPPED = 'Auto Pay stopped for this renewal. Open the invoice to pay the amount due.';

    public function up(): void
    {
        if (!Schema::hasColumn(self::TABLE, 'state')) Schema::table(self::TABLE, function (Blueprint $table) {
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
            $table->text('request')->nullable();
            $table->unsignedBigInteger('created_at')->nullable();
        });
        if (!Schema::hasTable('properties')) return;
        $users = 'App\\Models\\User';
        foreach (DB::table('properties')->where('model_type', $users)->where('key', 'like', 'ae_stripe_checkout_%')->orderBy('id')->get() as $property) {
            if (!preg_match('/^ae_stripe_checkout_([0-9]+)$/', $property->key, $match)) continue;
            DB::transaction(function () use ($property, $match, $users) {
                $old = json_decode((string) $property->value, true);
                $row = ['invoice_id' => (int) $match[1], 'user_id' => (int) $property->model_id];
                $stored = DB::table(self::TABLE)->where('invoice_id', $row['invoice_id'])->first();
                // A renewal reserved without authority: automatic_renewal with no renewal, or later a schedule row with none.
                $unauthorized = is_array($old) && empty($old['customer_payment'])
                    && (!empty($old['automatic_renewal']) && !is_array($old['renewal'] ?? null) || $stored && $stored->renewal === null);
                if (is_array($old) && !$stored?->state && ($debit = $this->debit($old, $unauthorized))) {
                    $debit['customer'] ??= DB::table('properties')->where('model_type', $users)
                        ->where('model_id', $property->model_id)->where('key', 'stripe_id')->value('value');
                    $row += $debit;
                }
                // Before the schedule had its own columns it sat in the same record.
                if (is_array($old['renewal'] ?? null) && !$stored) $row += $this->schedule($old['renewal']) + ['agreement_id' => $old['renewal']['agreement_id'] ?? null];
                if ($stored) DB::table(self::TABLE)->where('invoice_id', $row['invoice_id'])->update(array_diff_key($row, ['user_id' => true]));
                elseif (count($row) > 2) DB::table(self::TABLE)->insert($row);
                DB::table('properties')->where('id', $property->id)->delete();
            });
        }
    }

    /**
     * The debit columns for an old record, or null when it holds no debit. An $unauthorized one is retired with the
     * refusal the old code gave its Confirm. With an intent the cancel is owed and the customer is told once it ends.
     * Without one it ends with no notice, as it did before: nothing was charged and the invoice stays open to pay.
     */
    private function debit(array $old, bool $unauthorized): ?array
    {
        $params = is_array($old['params'] ?? null) ? $old['params'] : null;
        $intent = $old['intent'] ?? null;
        if (!empty($old['renewal_only']) || !$params && !$intent) return null;
        $sent = is_array($old['confirmation'] ?? null) ? $old['confirmation'] : null;
        [$state, $reason] = match (true) {
            !empty($old['state']) => ['hold', $old['reason'] ?? null],
            !empty($old['funds_pending']) => ['funds', null],
            // A stored cancel claim (action) is a cancel still owed, as retire is now.
            !empty($old['retire']) || !empty($old['action']) => ['retiring', $old['reason'] ?? $old['action']['reason'] ?? null],
            $unauthorized => ['retiring', self::AUTO_PAY_STOPPED],
            ($sent['phase'] ?? null) === 'observed' => ['action', null],
            $sent !== null => ['sent', null],
            default => ['prepared', null],
        };
        // Before Dec 4 an observed saved-card authentication kept its agreement and card in the confirmation only.
        $agreement = $old['agreement_id'] ?? $sent['agreement'] ?? null;
        $form = !empty($old['elements']) || $agreement === null;
        return ['key' => $old['key'] ?? null, 'state' => $state, 'intent_id' => $intent,
            'step' => $sent ? (str_ends_with((string) ($sent['key'] ?? ''), '_c2') ? 2 : 1) : null,
            'sent_at' => $sent ? (int) ($sent['sent_at'] ?? $old['created'] ?? 1) : null,
            'card' => $form ? null : $params['payment_method'] ?? $sent['params']['payment_method'] ?? null, 'customer' => $params['customer'] ?? null,
            'amount_minor' => $params['amount'] ?? null, 'by_customer' => !empty($old['customer_payment']),
            'needs_auto_pay' => isset($old['auto_pay_agreement']), 'reason' => $reason,
            'request' => $params ? json_encode(['create' => $params] + ($sent ? ['confirm' => $sent['params'] ?? []] : []), JSON_THROW_ON_ERROR) : null,
            'created_at' => isset($old['created']) ? (int) $old['created'] : null, 'agreement_id' => $form ? null : (int) $agreement];
    }

    /** The schedule columns for an old record's renewal. Its other keys are the frozen authority. */
    private function schedule(array $renewal): array
    {
        return ['renewal' => $renewal['state'] ?? null, 'retries' => (int) ($renewal['retries'] ?? 0) + (int) !empty($renewal['retry_due']),
            'cutoff' => $renewal['cutoff'] ?? null, 'due_at' => $renewal['next_at'] ?? null,
            'authority' => json_encode(array_diff_key($renewal, array_flip(['state', 'retries', 'retry_due', 'cutoff', 'next_at', 'agreement_id'])), JSON_THROW_ON_ERROR)];
    }

    public function down(): void
    {
        // The copy is one way: the debit columns stay with the table and the properties are not written back.
    }
};
