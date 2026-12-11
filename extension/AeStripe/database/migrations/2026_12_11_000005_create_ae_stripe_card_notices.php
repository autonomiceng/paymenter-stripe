<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

/**
 * Earlier versions queued the notice that a card saved while paying is ready in the user property
 * ae_stripe_notice_<sha256 of its token>, and kept each pass's position in the gateway setting
 * ae_stripe_notice_cursor_<pass>. This creates the queue table, copies each notice it can read into a row with the
 * same meaning and deletes its property, then deletes the positions. A property it cannot read stays where it is.
 */
return new class extends Migration
{
    private const TABLE = 'ae_stripe_card_notices';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            // One notice per user and token: the token is the paying tab's address for it.
            $table->unsignedBigInteger('user_id');
            $table->char('token', 32);
            $table->unsignedBigInteger('invoice_id');
            $table->string('intent_id');
            // The card's save receipt, marked when the notice is shown or dropped so a replayed save cannot queue it again.
            $table->string('receipt_key', 80)->nullable();
            // pending: saving not yet confirmed; failed: retries used up; ready: the message waits for the page; shown.
            $table->string('state', 16);
            $table->text('message')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('backoff')->default(0);
            $table->unsignedBigInteger('retry_at')->default(0);
            $table->unsignedBigInteger('created_at');
            $table->unique(['user_id', 'token']);
            $table->index(['state', 'retry_at']);
        });
        if (Schema::hasTable('properties')) {
            foreach (DB::table('properties')->where('model_type', 'App\\Models\\User')->where('key', 'like', 'ae_stripe_notice_%')->orderBy('id')->get() as $property) {
                if (!$row = $this->row($property)) continue;
                DB::transaction(function () use ($property, $row) {
                    DB::table(self::TABLE)->insertOrIgnore($row); // A copy whose property delete was lost is not copied twice.
                    DB::table('properties')->where('id', $property->id)->delete();
                });
            }
        }
        if (Schema::hasTable('settings')) DB::table('settings')->where('key', 'like', 'ae_stripe_notice_cursor_%')->delete();
    }

    /** The row for a stored notice, or null when it is not one: its token, owner, invoice or intent is missing or wrong. */
    private function row(object $property): ?array
    {
        $old = json_decode((string) $property->value, true);
        $token = $old['token'] ?? null;
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/', $token) || $property->key !== 'ae_stripe_notice_' . hash('sha256', $token)
            || ($old['user_id'] ?? null) != $property->model_id || !is_numeric($old['invoice_id'] ?? null) || !is_string($old['intent_id'] ?? null)) return null;
        $message = $old['notice']['message'] ?? null;
        $state = match (true) {
            !empty($old['consumed']) => 'shown',
            in_array($old['state'] ?? null, ['pending', 'failed'], true) => $old['state'],
            is_string($message) => 'ready',
            default => 'shown', // Nothing to show or retry: only retention reads it.
        };
        return ['user_id' => (int) $property->model_id, 'token' => $token, 'invoice_id' => (int) $old['invoice_id'], 'intent_id' => $old['intent_id'],
            'receipt_key' => is_string($old['receipt_key'] ?? null) ? $old['receipt_key'] : null, 'state' => $state, 'message' => $state === 'ready' ? $message : null,
            'attempts' => (int) ($old['attempts'] ?? 0), 'backoff' => (int) ($old['backoff'] ?? 0), 'retry_at' => (int) ($old['retry_at'] ?? 0),
            'created_at' => is_numeric($old['created_at'] ?? null) ? (int) $old['created_at'] : time()]; // Unknown age starts a retention period.
    }

    public function down(): void
    {
        // The copy is one way: queued notices are not written back to properties.
        Schema::dropIfExists(self::TABLE);
    }
};
