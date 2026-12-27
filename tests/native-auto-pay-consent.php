<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// The offline Request fake skips validation. Use Laravel's actual request macro and
// validator here: an implicit accepted rule can reject Off before its delete branch.
// Only dependencies/native models are loaded; all data lives in disposable SQLite.
$release = getenv('PAYMENTER_TEST_APP');
if (!$release || !is_file($release . '/vendor/autoload.php') || file_exists($release . '/.env')) {
    throw new RuntimeException('Use a pristine PAYMENTER_TEST_APP with vendor and no .env');
}
require $release . '/vendor/autoload.php';
require __DIR__ . '/../extension/AeStripe/AeStripe.php';

use App\Models\{Service, User};
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Providers\FoundationServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Facade, Http, Schema};
use Illuminate\Translation\{ArrayLoader, Translator};
use Illuminate\Validation\Factory;
use Paymenter\Extensions\Gateways\AeStripe\AeStripe;

$container = new Container; Container::setInstance($container);
$container->instance('app', $container);
$container->instance('config', new Repository(['audit' => ['enabled' => false]]));
$container->instance('events', new Dispatcher($container));
$container->instance('auth', new class { public function id() { return 7; } });
$container->instance('session', new Illuminate\Session\Store('test', new Illuminate\Session\ArraySessionHandler(1)));
// JSON responses do not need the factory's view/redirect services.
$container->instance(Illuminate\Contracts\Routing\ResponseFactory::class,
    (new ReflectionClass(Illuminate\Routing\ResponseFactory::class))->newInstanceWithoutConstructor());
$container->instance(Illuminate\Contracts\Validation\Factory::class,
    new Factory(new Translator(new ArrayLoader, 'en'), $container));
(new FoundationServiceProvider($container))->registerRequestValidation();
$capsule = new Manager($container);
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$capsule->setEventDispatcher($container['events']); $capsule->bootEloquent();
$container->instance('db', $capsule->getDatabaseManager());
$container->bind('db.schema', fn () => $capsule->getConnection()->getSchemaBuilder());
Facade::setFacadeApplication($container);
Http::preventStrayRequests();
Schema::create('users', fn ($t) => $t->id());
// The gateway's tables add keys to these native tables.
Schema::create('invoices', function ($t) { $t->id(); $t->foreignId('user_id'); $t->string('currency_code', 3); });
Schema::create('invoice_transactions', function ($t) { $t->id(); $t->string('transaction_id'); });
(require __DIR__ . '/../extension/AeStripe/database/migrations/2026_12_11_000001_create_ae_stripe_tables.php')->up();
Schema::create('extensions', function ($t) {
    $t->id(); $t->string('extension'); $t->string('type'); $t->boolean('enabled'); $t->softDeletes();
});
Schema::create('properties', function ($t) {
    $t->id(); $t->morphs('model'); $t->string('key'); $t->text('value'); $t->timestamps();
});
// Off also releases the saved card and every linked service, so their native tables exist.
Schema::create('billing_agreements', function ($t) {
    $t->id(); $t->foreignId('user_id'); $t->foreignId('gateway_id'); $t->timestamps(); $t->softDeletes();
});
Schema::create('services', function ($t) {
    $t->id(); $t->foreignId('user_id'); $t->string('subscription_id')->nullable(); $t->foreignId('billing_agreement_id')->nullable(); $t->timestamps();
});
Schema::create('audits', function ($t) {
    $t->id(); $t->nullableMorphs('user'); $t->string('event'); $t->morphs('auditable'); $t->text('old_values'); $t->text('new_values'); $t->timestamps();
});
DB::table('users')->insert([['id' => 7], ['id' => 8]]);
DB::table('extensions')->insert(['extension' => 'AeStripe', 'type' => 'gateway', 'enabled' => true]);
DB::table('billing_agreements')->insert([['id' => 91, 'user_id' => 7, 'gateway_id' => 1], ['id' => 92, 'user_id' => 8, 'gateway_id' => 1]]);
$gateway = new AeStripe([]);
$count = 0;
// The customer's Off route and the public turnOffAutoPay a host calls, twice, while every Stripe request fails: card
// removal may be unavailable, and Off must not need it.
foreach ([true, false] as $enabled) foreach (['route', 'call'] as $via) {
    DB::table('extensions')->update(['enabled' => $enabled]);
    foreach (['services', 'properties', 'audits', 'ae_stripe_auto_pay', 'ae_stripe_auto_pay_pending'] as $table) DB::table($table)->delete();
    $user = User::findOrFail(7);
    DB::table('ae_stripe_auto_pay')->insert(['user_id' => 7, 'card_id' => 91, 'consent_version' => AeStripe::AUTO_PAY_CONSENT,
        'consented_at' => time(), 'consent_generation' => 0]);
    // Linked and waiting services of the owner, then a Stripe subscription and a foreign owner that Off must keep.
    foreach ([[7, 7, null, 91], [9, 7, null, null], [10, 7, 'sub_fixture', 91], [8, 8, null, 92]] as [$id, $owner, $subscription, $agreement]) {
        Service::forceCreate(['id' => $id, 'user_id' => $owner, 'subscription_id' => $subscription, 'billing_agreement_id' => $agreement]);
        DB::table('ae_stripe_auto_pay_pending')->insert(['service_id' => $id, 'user_id' => $owner, 'consent_generation' => 0]);
    }
    $request = Request::create('/extensions/ae-stripe/auto-pay-default', 'POST',
        server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        content: '{"enabled":false}');
    if ($via === 'call') { $gateway->turnOffAutoPay($user); $gateway->turnOffAutoPay($user); }
    $response = $via === 'route' ? $gateway->saveAutoPayDefault($request) : null;
    if ($response && ($response->getStatusCode() !== 200 || $response->getData(true) !== ['ok' => true, 'enabled' => false])
        || DB::table('ae_stripe_auto_pay')->where('user_id', 7)->whereNotNull('consented_at')->exists()) {
        throw new RuntimeException("Minimal Off ($via) must clear the default with gateway " . ($enabled ? 'enabled' : 'paused'));
    }
    if (DB::table('audits')->pluck('user_id', 'event')->all() !== ['ae_stripe_auto_pay_off' => 7] || DB::table('audits')->count() !== 1) {
        throw new RuntimeException("Off ($via) must leave one audit entry naming who turned it off");
    }
    ++$count;
    $state = fn ($id) => [Service::findOrFail($id)->billing_agreement_id,
        DB::table('ae_stripe_auto_pay_pending')->where('service_id', $id)->count()];
    $released = $state(7) === [null, 0] && $state(9) === [null, 0];
    $kept = $state(10) === [91, 1] && $state(8) === [92, 1];
    if (!$released || !$kept) {
        throw new RuntimeException("Off ($via) must release only the owner's non-subscription services with gateway " . ($enabled ? 'enabled' : 'paused'));
    }
    ++$count;
}
echo "PASS: $count native Auto Pay revocation assertions (route and call, enabled and paused)\n";
