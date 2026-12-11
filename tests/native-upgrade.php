<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
$uploadProcess = function (array $command): array {
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not start native upload fixture');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($process), $output];
};
$uploadDirectory = sys_get_temp_dir() . '/ae-stripe-upload-' . bin2hex(random_bytes(8));
mkdir($uploadDirectory, 0700);
// Untracked files in the release sources (e.g. a stray .env) must never be packaged.
$untrackedProbes = [__DIR__ . '/../extension/AeStripe/.env-release-probe-' . bin2hex(random_bytes(4)),
    __DIR__ . '/../docs/untracked-release-probe-' . bin2hex(random_bytes(4)) . '.md'];
try {
    foreach ($untrackedProbes as $probe) {
        check(file_put_contents($probe, "untracked\n") !== false, 'Created release omission probe: ' . basename($probe));
    }
    // 27c4cc0 relocated the root traits; install its parent as the prior release.
    $priorRelease = '1d98099a94884137fc5fff7d63373146a5ecc65e';
    [$status, $output] = $uploadProcess(['git', '-C', dirname(__DIR__), 'archive', '--format=tar',
        '--output=' . $uploadDirectory . '/prior.tar', $priorRelease]);
    check($status === 0, 'Prior release archives offline: ' . $output);
    [$status, $output] = $uploadProcess(['python3', '-c',
        'import sys, tarfile; tarfile.open(sys.argv[1]).extractall(sys.argv[2], filter="data")',
        $uploadDirectory . '/prior.tar', $uploadDirectory . '/prior-source']);
    check($status === 0, 'Prior release source extracts offline: ' . $output);
    [$status, $output] = $uploadProcess(['python3', $uploadDirectory . '/prior-source/tools/build_release.py',
        '--output', $uploadDirectory . '/prior.zip']);
    check($status === 0, 'Prior release ZIP builds with its own builder: ' . $output);
    [$status, $output] = $uploadProcess(['python3', '-c',
        'import sys, zipfile; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])',
        $uploadDirectory . '/prior.zip', $uploadDirectory . '/installed']);
    check($status === 0 && is_file($uploadDirectory . '/installed/StripeSaved/Checkout.php')
        && !is_dir($uploadDirectory . '/installed/StripeSaved/Concerns'), 'Installed fixture uses prior root-trait layout: ' . $output);
    [$status, $output] = $uploadProcess(['python3', __DIR__ . '/build-release.py']);
    check($status === 0, 'Release entry safety regression tests: ' . $output);
    // The uploaded candidate always comes from the current checkout.
    [$status, $output] = $uploadProcess(['python3', __DIR__ . '/../tools/build_release.py',
        '--output', $uploadDirectory . '/AeStripe.zip']);
    check($status === 0, 'Native ZIP builds offline: ' . $output);
    [$status, $output] = $uploadProcess(['python3', '-c',
        'import sys, zipfile; archive = zipfile.ZipFile(sys.argv[1]); [archive.extractall(path) for path in sys.argv[2:]]',
        $uploadDirectory . '/AeStripe.zip', $uploadDirectory . '/extracted']);
    check($status === 0, 'Current native ZIP extracts as the uploaded candidate: ' . $output);
    foreach ($untrackedProbes as $probe) {
        $entry = $uploadDirectory . '/extracted/AeStripe/' . (str_contains($probe, '/docs/') ? 'docs/' : '') . basename($probe);
        check(!file_exists($entry), 'Native ZIP omits untracked ' . basename($probe));
    }
    foreach (['installed/StripeSaved', 'absent'] as $index => $installedCopy) {
        $candidate = $uploadDirectory . '/candidate-' . $index;
        [$status, $output] = $uploadProcess(['python3', '-c',
            'import sys, zipfile; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])',
            $uploadDirectory . '/AeStripe.zip', $candidate]);
        check($status === 0, 'Each upload has a fresh extraction: ' . $output);
        [$status, $output] = $uploadProcess([PHP_BINARY, '-n', '-d', 'auto_prepend_file=' . __DIR__ . '/entered.php', __DIR__ . '/native-upload-probe.php',
            $uploadDirectory . '/' . $installedCopy, $candidate . '/AeStripe']);
        check($status === 0 && trim($output) === 'PASS: native upload detected gateway AeStripe',
            'Native upload detects gateway with ' . $installedCopy . ': ' . $output);
    }
} finally {
    foreach ($untrackedProbes as $probe) if (is_file($probe)) unlink($probe);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadDirectory,
        FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir()) rmdir($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir($uploadDirectory);
}

// php_strip_whitespace works under php -n without the optional tokenizer extension.
// Ignore comments and quoted strings when checking for non-class declarations. Classes own their methods, so only the
// panel kit keeps traits; views are templates. Payments/Settlement.php is the only native money writer, and every
// namespace that reads time() needs a fake clock in tests/fakes.php so fixtures never meet the wall clock. Epoch
// deadlines read unqualified time(), never now()->timestamp or \time(), so one fake moves them all. Each owner below
// is the one way AGENTS.md "Decisions" names.
$extension = realpath(__DIR__ . '/../extension/AeStripe');
$moneyWriters = $clockReaders = [];
$owners = [
    // Cache mutexes have two wait policies: the saved-card lock and the provider lock.
    'Cache::lock' => [['Cards/Index.php', 'ExtensionLocks.php'], '/\bCache::(?:store\([^)]*\)->)?lock\s*\(/'],
    // The outbox stores a staff or customer bell once per event, after commit.
    'a persistent notification' => [['Notices/Outbox.php'],
        '/\bNotification::(?:create|insert|forceCreate|firstOrCreate|updateOrCreate)\s*\(|notifications\(\)\s*->\s*create|sendToDatabase\s*\(/'],
    // Client sends with runtime settings; Endpoint and AdoptionStore check other accounts' credentials.
    'StripeRequest' => [['Stripe/Client.php', 'Stripe/Endpoint.php', 'AdoptionStore.php', 'StripeRequest.php'], '/\bStripeRequest::(?!API_VERSION\b)\w+\s*\(/'],
    // Customers::id reads the user's Stripe customer and Customers::owns compares an object's customer with it; migrations copy old rows.
    'the stripe_id property' => [['Cards/Customers.php', 'database/'], '/[\x27"]key[\x27"]\s*(?:,|=>)\s*[\x27"]stripe_id[\x27"]/'],
    // ExtensionLocks::user and holdsUser name the user's scope.
    'the user scope by name' => [['ExtensionLocks.php'], '/ExtensionLocks::(?:transaction|holds)\(\s*[\x27"]user:/'],
    // Notices/Outbox stores and delivers notices; migrations own the table. An owner ending in / is a folder.
    'the outbox table' => [['Notices/', 'database/'], '/[\x27"]ae_stripe_outbox[\x27"]/'],
    // Settings::gatewayQuery finds this gateway's row.
    'a gateway row lookup' => [['Stripe/Settings.php'], '/Gateway::where\(\s*[\x27"]extension[\x27"]\s*,\s*[\x27"]AeStripe[\x27"]/'],
];
$misplaced = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($extension, FilesystemIterator::SKIP_DOTS)) as $file) {
    $path = substr($file->getPathname(), strlen($extension) + 1);
    if ($file->getExtension() !== 'php' || str_starts_with($path, 'Panel/') || str_starts_with($path, 'resources/')) continue;
    $code = php_strip_whitespace($file->getPathname());
    $source = preg_replace('/\x27(?:[^\x27\\\\]|\\\\.)*\x27|"(?:[^"\\\\]|\\\\.)*"/s', '', $code);
    if (!str_contains($path, '/')) check(preg_match('/\b(?:trait|interface|enum)\s+[A-Za-z_]/', $source) === 0,
        $path . ': native uploader root may declare only classes');
    else check(preg_match('/\btrait\s+[A-Za-z_]/', $source) === 0, $path . ': only Panel/ may declare traits');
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
