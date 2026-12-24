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
    [$status, $output] = $uploadProcess(['python3', __DIR__ . '/build-release.py']);
    check($status === 0, 'Release entry safety regression tests: ' . $output);
    [$status, $output] = $uploadProcess(['python3', '-c',
        'import sys, zipfile; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])',
        __DIR__ . '/../tools/stripe-php.zip', $uploadDirectory . '/unscoped']);
    check($status === 0, 'The original SDK extracts offline: ' . $output);
    $unscoped = glob($uploadDirectory . '/unscoped/*/lib', GLOB_ONLYDIR)[0];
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
    // A fresh upload, with the original SDK loaded before the bundled copy and after it.
    foreach (['0', '1'] as $order) {
        $candidate = $uploadDirectory . '/candidate-' . $order;
        [$status, $output] = $uploadProcess(['python3', '-c',
            'import sys, zipfile; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])',
            $uploadDirectory . '/AeStripe.zip', $candidate]);
        check($status === 0, 'Each upload has a fresh extraction: ' . $output);
        [$status, $output] = $uploadProcess([PHP_BINARY, '-n', '-d', 'auto_prepend_file=' . __DIR__ . '/entered.php', __DIR__ . '/native-upload-probe.php',
            $candidate . '/AeStripe', $unscoped, $order]);
        check($status === 0 && trim($output) === 'PASS: native upload detected gateway AeStripe',
            'Native upload detects the gateway, original SDK ' . ($order === '0' ? 'first' : 'second') . ': ' . $output);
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
