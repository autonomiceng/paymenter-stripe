<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// php_strip_whitespace works under php -n without the optional tokenizer extension.
// Ignore comments and quoted strings when checking for non-class declarations. Classes own their methods, so no file
// declares a trait; views are templates. Payments/Settlement.php is the only native money writer, and every
// namespace that reads time() needs a fake clock in tests/fakes.php so fixtures never meet the wall clock. Epoch
// deadlines read unqualified time(), never now()->timestamp or \time(), so one fake moves them all. Each owner below
// is the one way docs/conventions.md "Decisions" names.
$extension = realpath(__DIR__ . '/../extension/AeStripe');
$moneyWriters = $clockReaders = [];
$owners = [
    // Cache mutexes have two wait policies: the saved-card lock and the provider lock.
    'Cache::lock' => [['Cards/Index.php', 'ExtensionLocks.php'], '/\bCache::(?:store\([^)]*\)->)?lock\s*\(/'],
    // The outbox stores a staff or customer bell once per event, after commit.
    'a persistent notification' => [['Notices/Outbox.php'],
        '/\bNotification::(?:create|insert|forceCreate|firstOrCreate|updateOrCreate)\s*\(|notifications\(\)\s*->\s*create|sendToDatabase\s*\(/'],
    // Client sends with runtime settings; Endpoint checks credentials supplied for a save or move.
    'StripeRequest' => [['Stripe/Client.php', 'Stripe/Endpoint.php', 'StripeRequest.php'], '/\bStripeRequest::(?!API_VERSION\b|sameRelease\b)\w+\s*\(/'],
    // Customers::id reads the user's Stripe customer and Customers::owns compares an object's customer with it.
    'the stripe_id property' => [['Cards/Customers.php'], '/[\x27"]key[\x27"]\s*(?:,|=>)\s*[\x27"]stripe_id[\x27"]/'],
    // ExtensionLocks::user and holdsUser name the user's scope.
    'the user scope by name' => [['ExtensionLocks.php'], '/ExtensionLocks::(?:transaction|holds)\(\s*[\x27"]user:/'],
    // Notices/Outbox stores and delivers notices; migrations own the table. An owner ending in / is a folder.
    'the outbox table' => [['Notices/', 'database/'], '/[\x27"]ae_stripe_outbox[\x27"]/'],
    // Payments/Attempt.php reads and writes attempts and renewals; migrations own the tables.
    'the attempts table' => [['Payments/Attempt.php', 'database/'], '/[\x27"]ae_stripe_attempts[\x27"]/'],
    'the renewals table' => [['Payments/Attempt.php', 'database/'], '/[\x27"]ae_stripe_renewals[\x27"]/'],
    'the card saves table' => [['Cards/Saves.php', 'database/'], '/[\x27"]ae_stripe_card_saves[\x27"]/'],
    'the card methods and reservations tables' => [['Cards/Index.php', 'database/'], '/[\x27"]ae_stripe_card_(?:methods|reservations)[\x27"]/'],
    'the removal members table' => [['Cards/Removal.php', 'database/'], '/[\x27"]ae_stripe_card_removals[\x27"]/'],
    'a creation claim table' => [['Stripe/Claim.php', 'database/'], '/[\x27"]ae_stripe_(?:customer|setup)_claims[\x27"]/'],
    // AutoPay/Account reads and writes the Auto Pay tables; migrations own them.
    'an Auto Pay table' => [['AutoPay/Account.php', 'database/'], '/[\x27"]ae_stripe_auto_pay(?:_pending)?[\x27"]/'],
    // Receipts/Disputes reads and writes the dispute holds; migrations own the table.
    'the service holds table' => [['Receipts/Disputes.php', 'database/'], '/[\x27"]ae_stripe_service_holds[\x27"]/'],
    'the payment reviews table' => [['Payments/Reviews.php', 'database/'], '/[\x27"]ae_stripe_payment_reviews[\x27"]/'],
    'an audit new_values query' => [[], '/new_values->/'],
    // Settings::gatewayQuery finds this gateway's row.
    'a gateway row lookup' => [['Stripe/Settings.php'], '/Gateway::where\(\s*[\x27"]extension[\x27"]\s*,\s*[\x27"]AeStripe[\x27"]/'],
    // Only code that records money Stripe already took runs beside bundled Stripe; anything else asks BundledGateway::takesPayments.
    'BundledGateway::recordsPayments' => [['Webhook.php', 'Payments/Fees.php', 'Payments/Checkout.php', 'Payments/PaymentCheck.php', 'Receipts/Returns.php'], '/\bBundledGateway::recordsPayments\s*\(/'],
];
$storedLiterals = [];
foreach (['Payments/AttemptState', 'Receipts/EntryKind', 'Receipts/CashStatus', 'Cards/CardNoticeState', 'Notices/OutboxState'] as $enum) {
    $class = 'Paymenter\\Extensions\\Gateways\\AeStripe\\' . str_replace('/', '\\', $enum);
    foreach ($class::cases() as $case) $storedLiterals[$case->value][] = $enum . '.php';
}
// Skip pending, failed and sent because native invoice, transaction, mail and Stripe statuses share those words.
unset($storedLiterals['pending'], $storedLiterals['failed'], $storedLiterals['sent']);
$misplaced = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($extension, FilesystemIterator::SKIP_DOTS)) as $file) {
    $path = substr($file->getPathname(), strlen($extension) + 1);
    if ($file->getExtension() !== 'php' || (str_starts_with($path, 'resources/') || str_starts_with($path, 'vendor/'))) continue;
    $code = php_strip_whitespace($file->getPathname());
    $source = preg_replace('/\x27(?:[^\x27\\\\]|\\\\.)*\x27|"(?:[^"\\\\]|\\\\.)*"/s', '', $code);
    if (!str_contains($path, '/')) check(preg_match('/\b(?:trait|interface|enum)\s+[A-Za-z_]/', $source) === 0,
        $path . ': native uploader root may declare only classes');
    else check(preg_match('/\btrait\s+[A-Za-z_]/', $source) === 0, $path . ': classes own their methods; declare no traits');
    if ($path !== 'Payments/Settlement.php' && (preg_match('/ExtensionHelper::\s*(?:add\w*|\{)|withoutEvents|Credit::create|InvoiceTransaction::create|transactions\(\)->create/', $source)
        || preg_match('/DB::table\(\s*[\x27"]invoice_transactions[\x27"]/', $code))) $moneyWriters[] = $path;
    if (preg_match('/(?<![\w\\\\>:$])time\s*\(/', $source) && preg_match('/\bnamespace\s+([\w\\\\]+)\s*;/', $source, $namespace))
        $clockReaders[$namespace[1]] = $path;
    if (preg_match('/\bnow\(\)\s*->\s*timestamp\b|\\\\time\s*\(/', $source))
        $misplaced[] = $path . ' reads epoch time from now()->timestamp or \\time(); use time()';
    if (preg_match('/\b(?:Log::\w+|noticeWarning)\(\s*(?![\x27"]AeStripe )[\x27"]/', $code))
        $misplaced[] = $path . ' logs a message without the "AeStripe " prefix';
    if (preg_match('/catch\s*\([^)]*(?:Request|Connection)Exception[^)]*\$(\w+)\)\s*\{[^}]*?(?:report\(\s*\$\1\s*\)|Log::\w+\(\s*\$\1\b|=>\s*\$\1\s*[,\]])/', $source)
        || preg_match('/\b(?:Log::\w+|noticeWarning)\([^;]*[\x27"]\w*(?:intent|method|customer|card)(?:_id)?[\x27"]\s*=>/', $code))
        $misplaced[] = $path . ' logs a raw Stripe request exception or a context key named for a Stripe id; use ErrorRead::context()';
    // Result keys and the native refund action use the same words.
    $stored = preg_replace([
        '/\$\w+\[\s*[\x27"]hold[\x27"]\s*\]/',
        '/[\x27"](?:hold|allocation|dispute)[\x27"]\s*=>/',
        '/getName\(\)\s*===\s*[\x27"]refund[\x27"]/',
    ], '', $code);
    foreach ($storedLiterals as $value => $files) {
        if (in_array($path, $files, true)) continue;
        $literal = '[\x27"]' . preg_quote($value, '/') . '[\x27"]';
        if (preg_match('/' . $literal . '/', $stored))
            $misplaced[] = $path . ' uses literal ' . $value . ' outside ' . implode(', ', $files);
    }
    foreach ($owners as $what => [$allowed, $pattern]) {
        $owned = array_filter($allowed, fn ($owner) => str_ends_with($owner, '/') ? str_starts_with($path, $owner) : $path === $owner);
        if (!$owned && preg_match($pattern, $code)) $misplaced[] = $path . ' uses ' . $what . ' outside ' . implode(', ', $allowed);
    }
}
check($misplaced === [], implode('; ', $misplaced));
check($moneyWriters === [], 'Only Payments/Settlement.php may add payments, credit or invoice_transactions rows: ' . implode(', ', $moneyWriters));
preg_match_all('/namespace\s+([\w\\\\]+)\s*\{\s*function time\(/', file_get_contents(__DIR__ . '/fakes.php'), $fakes);
$unfaked = array_diff_key($clockReaders, array_flip($fakes[1]));
check($unfaked === [], 'Add a time() fake to tests/fakes.php for the namespace of ' . implode(', ', $unfaked));
