<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, Gateway, Invoice, Notification, Properties, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{DB, Http};

(function () use ($gateway) {
    $handler = Http::$handler; $rows = Invoice::$rows; $user = User::$row; $console = $GLOBALS['fakeConsole'] ?? true;
    $payments = ExtensionHelper::$payments; $agreements = ExtensionHelper::$agreements;
    $audits = Audit::$rows; $notices = Notification::$rows; $enabled = Gateway::$enabled;
    $receiptTables = ['ae_stripe_auto_pay' => []] + array_intersect_key(DB::$tables, array_flip(['ae_stripe_receipts', 'ae_stripe_receipt_entries', 'ae_stripe_auto_pay']));
    foreach (['ae_stripe_card_methods', 'ae_stripe_card_saves', 'ae_stripe_card_reservations', 'ae_stripe_card_removals',
        'ae_stripe_customer_claims', 'ae_stripe_setup_claims', 'ae_stripe_transaction_methods'] as $table) $receiptTables[$table] = DB::$tables[$table] ?? [];
    $receiptTables['ae_stripe_payment_reviews'] = DB::$tables['ae_stripe_payment_reviews'] ?? [];
    $receiptTables['ae_stripe_attempts'] = DB::$tables['ae_stripe_attempts'] ?? []; // A case's open payment stays in its case.
    $run = function ($name, $test) use ($gateway) {
        if (($only = getenv('AE_STRIPE_CHARGE_CASE')) && $only !== $name) return;
        $GLOBALS['fakeConsole'] = false;
        User::$row = new User(new Properties('cus_owner'));
        clearCardRecords(User::$row);
        $invoice = new Invoice(User::$row); $invoice->id = 920; Invoice::$rows[920] = $invoice;
        DB::$tables['ae_stripe_payment_reviews'] = DB::$tables['ae_stripe_transaction_methods'] = [];
        ExtensionHelper::$payments = []; DB::$tables['ae_stripe_receipts'] = []; DB::$tables['ae_stripe_outbox'] = []; Audit::$rows = []; Notification::$rows = []; Gateway::$enabled = true; DB::$tables['ae_stripe_receipt_entries'] = []; DB::$tables['ae_stripe_attempts'] = DB::$tables['ae_stripe_renewals'] = DB::$tables['ae_stripe_card_notices'] = DB::$tables['ae_stripe_auto_pay'] = [];
        ExtensionHelper::$agreements = ['pm_test' => ['id' => 4, 'user_id' => 7, 'gateway_id' => 3],
            'pm_other' => ['id' => 5, 'user_id' => 7, 'gateway_id' => 3]];
        $stripe = new class {
            public array $intents = [], $setups = [], $cache = [], $charges = [], $confirms = [], $refunds = [];
            public $beforeCreate, $beforeConfirm, $failure;
            public string $status = 'succeeded';
            public bool $loseCreate = false, $loseConfirm = false, $dropCreate = false, $strictElements = false;
            public function request($verb, $path, $data) {
                if ($path === '/customers/cus_owner') return ['id' => 'cus_owner'];
                if ($path === '/customer_sessions') return ['client_secret' => 'cuss_test'];
                if ($path === '/setup_intents') {
                    $id = 'seti_display';
                    return $this->setups[$id] = (object) ['id' => $id, 'status' => 'requires_payment_method',
                        'customer' => $data['customer'], 'client_secret' => 'fixture-secret', 'metadata' => (object) $data['metadata']];
                }
                if ($path === '/setup_intents/seti_display') return $this->setups['seti_display'];
                if (str_starts_with($path, '/payment_methods/')) return (object) ['id' => substr($path, 17), 'customer' => 'cus_owner', 'type' => 'card',
                    'card' => (object) ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 4, 'exp_year' => 2030]];
                if ($this->failure) ($this->failure)($verb, $path, $data);
                if (str_starts_with($path, '/charges/ch_')) {
                    foreach (array_reverse($this->intents) as $intent) if (($intent->latest_charge ?? null) === basename($path)) return StripeHttp::charge($intent);
                    return (object) ['id' => basename($path)];
                }
                $key = end(Http::$calls)[3]['Idempotency-Key'] ?? null;
                if ($verb === 'post' && $key && isset($this->cache[$key])) return clone $this->cache[$key];
                if ($path === '/refunds') {
                    if ($verb === 'get') return (object) ['data' => array_values(array_filter($this->refunds, fn ($r) => $r->payment_intent === $data['payment_intent'])), 'has_more' => false];
                    return $this->refunds[$key] ??= (object) ['id' => 're_attempt', 'payment_intent' => $data['payment_intent'],
                        'amount' => $data['amount'], 'currency' => 'usd', 'metadata' => (object) $data['metadata'], 'status' => 'succeeded'];
                }
                if ($path === '/payment_intents') {
                    if (isset($data['automatic_payment_methods'], $data['confirmation_method'])) throw new RequestException(400, ['error' => ['message' => 'You may only specify one of these parameters: automatic_payment_methods, confirmation_method.']]);
                    if ($this->dropCreate) { $this->dropCreate = false; throw new ConnectionException('Never reached Stripe'); }
                    if ($this->beforeCreate) ($this->beforeCreate)();
                    if ($key && isset($this->cache[$key])) return clone $this->cache[$key];
                    $id = 'pi_test' . (count($this->intents) + 1);
                    $intent = (object) ['id' => $id, 'status' => 'requires_payment_method', 'amount_received' => 0,
                        'client_secret' => $id . '_secret', 'confirmation_method' => $data['confirmation_method'] ?? 'automatic', 'payment_method' => $data['payment_method'] ?? null,
                        'amount' => $data['amount'], 'currency' => $data['currency'], 'customer' => $data['customer'],
                        'payment_method_types' => $data['allowed_payment_method_types'] ?? ['card', 'klarna', 'link', 'cashapp'],
                        'metadata' => (object) $data['metadata']];
                    $this->intents[$id] = $intent;
                    if (!empty($data['confirm'])) $this->settle($intent, $data);
                    $this->cache[$key] = clone $intent;
                    if ($this->loseCreate) { $this->loseCreate = false; throw new ConnectionException('Lost create'); }
                    return clone $intent;
                }
                if (!preg_match('~^/payment_intents/(pi_[a-zA-Z0-9]+)(/confirm|/cancel)?$~', $path, $match)) throw new RuntimeException('Unexpected payment request ' . $path);
                $intent = $this->intents[$match[1]] ?? throw new RequestException(404);
                if ($verb === 'get') {
                    $copy = $intent->status === 'succeeded' ? StripeHttp::withCharge($intent) : clone $intent;
                    if (($data['expand'] ?? []) === ['latest_charge.refunds'] && $copy->status === 'succeeded') {
                        $copy->latest_charge = (object) StripeHttp::charge($copy);
                    } elseif (($data['expand'] ?? []) === ['latest_charge']) $copy->latest_charge = (object) ['id' => $intent->latest_charge ?? 'ch_attempt', 'disputed' => false];
                    return $copy;
                }
                if (($match[2] ?? '') === '/confirm') {
                    // Observed on Stripe TEST / 2025-07-30.basil in the live pass; this is only a regression fixture.
                    if (isset($data['confirmation_token']) && $intent->confirmation_method === 'manual') throw new RequestException(400, ['error' => ['param' => 'confirmation_method', 'message' => 'Payment details were collected through Stripe Elements and cannot be confirmed with a Payment Intent configured with manual confirmation_method.']]);
                    // Model the mismatched configuration recovered from r30f, where Elements collected
                    // card/Link but the intent had card/Klarna/Link/Cash App. The original 400 body was not retained.
                    if ($this->strictElements && isset($data['confirmation_token']) && $intent->payment_method_types !== ['card', 'link']) {
                        throw new RequestException(400, ['error' => ['type' => 'invalid_request_error',
                            'param' => 'payment_method_types', 'message' => 'Deferred Elements and PaymentIntent payment method types do not match.']]);
                    }
                    if (!in_array($intent->status, ['requires_payment_method', 'requires_confirmation'], true)) throw new RequestException(400, ['error' => ['code' => 'payment_intent_unexpected_state']]);
                    if ($this->beforeConfirm) ($this->beforeConfirm)($intent, $data);
                    $this->confirms[] = [$key, $data, $intent->amount];
                    // A token confirmation attaches the token's new method and the request's per-method options.
                    if (isset($data['confirmation_token'])) $intent->payment_method = 'pm_paid';
                    elseif (isset($data['payment_method'])) $intent->payment_method = $data['payment_method']; // Stripe keeps the confirmed method.
                    if (isset($data['payment_method_options'])) $intent->payment_method_options = json_decode(json_encode($data['payment_method_options']));
                    $this->settle($intent, $data);
                    $this->cache[$key] = clone $intent;
                    if ($this->loseConfirm) { $this->loseConfirm = false; throw new ConnectionException('Lost confirm'); }
                    return clone $intent;
                }
                if (($match[2] ?? '') === '/cancel') {
                    if (!in_array($intent->status, ['requires_payment_method', 'requires_confirmation', 'requires_action', 'requires_capture'], true)) throw new RequestException(400);
                    $intent->status = 'canceled';
                }
                else {
                    if (isset($data['amount']) && $intent->currency === 'usd' && $data['amount'] < 50) throw new RequestException(400, ['error' => ['code' => 'amount_too_small']]);
                    foreach ($data as $field => $value) {
                        if ($field === 'metadata') $intent->metadata = (object) array_replace((array) $intent->metadata, $value);
                        else $intent->$field = is_array($value) ? json_decode(json_encode($value)) : $value;
                    }
                    $intent->last_payment_error = null; // Stripe clears this on any successful update.
                }
                return clone $intent;
            }
            private function settle($intent, $data) {
                if ($intent->status === 'succeeded') return;
                $intent->latest_charge = 'ch_test' . count($this->confirms);
                $intent->status = $this->status;
                if ($this->status === 'succeeded') { $intent->amount_received = $intent->amount; $this->charges[] = [$intent->id, $intent->amount, $data['payment_method'] ?? null]; }
            }
        };
        Http::$handler = fn ($verb, $path, $data) => $stripe->request($verb, $path, $data);
        $test($invoice, $stripe);
    };
    try {
        require __DIR__ . '/charge-attempts-cards.php';
        require __DIR__ . '/charge-attempts-auto-pay.php';
        require __DIR__ . '/charge-attempts-notices.php';
        require __DIR__ . '/charge-attempts-receipts.php';
        require __DIR__ . '/charge-attempts-payments-cancellation.php';
        require __DIR__ . '/charge-attempts-payments-checkout.php';
        require __DIR__ . '/charge-attempts-payments-settlement.php';
        require __DIR__ . '/charge-attempts-payments-charges.php';
    } finally {
        Http::$handler = $handler; Invoice::$rows = $rows; User::$row = $user; Gateway::$enabled = $enabled;
        ExtensionHelper::$payments = $payments; ExtensionHelper::$agreements = $agreements; Audit::$rows = $audits;
        DB::$tables = array_replace(DB::$tables, $receiptTables);
        Notification::$rows = $notices; Notification::$fail = false; DB::$beforeUserLock = null; DB::$afterTransaction = null; $GLOBALS['fakeConsole'] = $console;
    }
})();
