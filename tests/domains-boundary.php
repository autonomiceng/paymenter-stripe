<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
(function () {
    // CI runs php -n, which leaves a shared tokenizer extension unloaded.
    if (!extension_loaded('tokenizer') && !dl('tokenizer.' . PHP_SHLIB_SUFFIX)) {
        throw new RuntimeException('The Domains boundary check needs the tokenizer extension.');
    }
    // Inspect PHP tokens, not comments or the shared domains-* skin classes.
    $peer = static function (array $tokens, bool $adapter = false): bool {
        foreach ($tokens as $token) {
            if (!is_array($token) || !in_array($token[0], [
                T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE,
                T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE,
            ], true)) continue;
            $name = str_replace('\\\\', '\\', trim($token[1], "'\""));
            $name = str_replace(["\\'", '\\"'], ["'", '"'], $name);
            // The adapter names the published contract as a type, never as a class-name string.
            if ($adapter && ($token[0] !== T_CONSTANT_ENCAPSED_STRING && strtolower(ltrim($name, '\\')) === 'paymenter\\extensions\\servers\\domains\\contracts\\renewalauthority'
                || $token[0] === T_CONSTANT_ENCAPSED_STRING && in_array($name, ['Domains', 'domains', 'domains.time_zone'], true))) continue;
            if (preg_match('~(?:^|\\\\)domains(?:\\\\|$)|\bdomains_|^domains(?:\\.|::)~i', $name)) return true;
        }
        return false;
    };
    $violates = static function (string $source, bool $blade = false) use ($peer): bool {
        if ($blade) $source = preg_replace('/{{--.*?--}}/s', '', $source);
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) continue;
            if ($token[0] !== T_INLINE_HTML) {
                if ($peer([$token])) return true;
                continue;
            }
            if (!$blade) continue;
            if (preg_match('/<x-domains::/i', $token[1])) return true;
            preg_match_all('/(?<!@)@php\b(?!\s*\()(.*?)@endphp/s', $token[1], $blocks);
            foreach ($blocks[1] as $block) {
                if ($peer(token_get_all('<?php ' . $block))) return true;
            }
            // Bound component attributes are PHP expressions too.
            preg_match_all('/\s:[\w:-]+\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $token[1], $bound);
            foreach (array_merge($bound[1], $bound[2]) as $expression) {
                if ($peer(token_get_all('<?php ' . $expression))) return true;
            }
            // Blade expressions and directives are PHP even without PHP opening tags.
            // Tokenize their bodies up to the matching delimiter, including nested calls.
            preg_match_all('/{{|{!!|(?<!@)@\w+\s*\(/', $token[1], $starts, PREG_OFFSET_CAPTURE);
            foreach ($starts[0] as [$start, $offset]) {
                $body = substr($token[1], $offset + strlen($start));
                $depth = 0;
                $directive = str_ends_with($start, '(');
                foreach (token_get_all('<?php ' . $body) as $part) {
                    if ($directive && $part === ')' && $depth === 0) break;
                    if (!$directive && $part === '}' && $depth === 0) break;
                    if ($part === '(' || $part === '{' || $part === '[') ++$depth;
                    if ($part === ')' || $part === '}' || $part === ']') --$depth;
                    if ($peer([$part])) return true;
                }
            }
        }
        return false;
    };
    $fixtures = [
        'qualified import' => '<?php use Paymenter\\Extensions\\Servers\\Domains\\Models\\Account;',
        'grouped alias' => '<?php use Paymenter\\Extensions\\Servers\\{dOmAiNs\\Models\\Account as Peer};',
        'namespace group' => '<?php use Paymenter\\Extensions\\Servers\\{Domains as Peer};',
        'fully qualified class' => '<?php \\Paymenter\\Extensions\\Servers\\Domains\\Contracts\\RenewalAuthority::class;',
        'contract class string' => '<?php app("Paymenter\\\\Extensions\\\\Servers\\\\Domains\\\\Contracts\\\\RenewalAuthority");',
        'implementation class' => '<?php \\Paymenter\\Extensions\\Servers\\Domains\\Renewal\\Cycle\\AutoPayAuthorization::class;',
        'relative name' => '<?php namespace\\Domains\\Service::class;',
        'dynamic class string' => <<<'CODE'
<?php class_exists('Paymenter\\Extensions\\Servers\\Domains\\Services\\RenewalAutoPay');
CODE,
        'extension identity' => '<?php $service->extension === "Domains";',
        'table' => '<?php DB::table("domains_operations");',
        'table in SQL' => '<?php DB::select("select * from domains_operations");',
        'configuration' => '<?php config("domains.time_zone");',
        'view' => '<?php view("domains::partials.demo-tag");',
        'Blade include' => '@include("domains::partials.demo-tag")',
        'Blade component' => '<x-domains::panel.row />',
        'bound Blade attribute' => '<x-filament-panels::header :heading="config(\'domains.time_zone\')" />',
        'bound dynamic component' => '<x-dynamic-component :component="\'domains::panel.row\'" />',
        'Blade echo' => '{{ \\Paymenter\\Extensions\\Servers\\Domains\\Models\\Domain::count() }}',
        'Blade PHP block' => '@php $view = view("domains::admin.trace-step"); @endphp',
        'Blade directive' => '@if (config("domains.time_zone")) @endif',
    ];
    foreach ($fixtures as $form => $source) {
        if (!$violates($source, !str_starts_with($source, '<?php'))) throw new RuntimeException("Missed Domains reference: $form");
        if (str_starts_with($source, '<?php') && $peer(token_get_all($source), true) === in_array($form, [
            'fully qualified class', 'extension identity', 'configuration',
        ], true)) throw new RuntimeException("Incorrect adapter allowance: $form");
    }
    if ($violates('<?php /* Servers\\Domains */ $class = "domains-panel-row";')
        || $violates('{{-- @include("domains::example") --}} <div class="domains-panel-row"></div>', true)) {
        throw new RuntimeException('Comments and shared skin classes are not extension dependencies');
    }
    $root = dirname(__DIR__) . '/extension/AeStripe';
    $violations = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = $file->getPathname();
        if (!str_ends_with($path, '.php')) continue;
        $source = file_get_contents($path);
        if ($path === $root . '/DomainsRenewal.php' ? $peer(token_get_all($source), true)
            : $violates($source, str_ends_with($path, '.blade.php'))) {
            $violations[] = substr($path, strlen($root) + 1);
        }
    }
    sort($violations);
    if ($violations) throw new RuntimeException('Unapproved Domains references: ' . implode(', ', $violations));
    echo "PASS: Domains boundary (" . count($fixtures) . " rejected forms)\n";
})();
