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
    [$status, $output] = $uploadProcess(['python3', '-c',
        'import sys, zipfile; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])',
        __DIR__ . '/../tools/stripe-php-23.1.0.zip', $uploadDirectory . '/unscoped']);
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
    $upgrade = $uploadDirectory . '/upgraded/extensions/Gateways';
    // Use the last AeStripe before the SDK to exercise an upgrade of the same extension.
    $base = 'db3603860157e286610fc67318cf3e26a3ce4e98';
    [$status, $output] = $uploadProcess(['git', '-C', dirname(__DIR__), 'archive', '--format=tar',
        '--output=' . $uploadDirectory . '/base.tar', $base, 'extension/AeStripe']);
    check($status === 0, 'The previous AeStripe archives offline: ' . $output);
    [$status, $output] = $uploadProcess(['python3', '-c',
        'import shutil, sys, tarfile; tarfile.open(sys.argv[1]).extractall(sys.argv[2], filter="data");'
            . 'shutil.copytree(sys.argv[2] + "/extension/AeStripe", sys.argv[3] + "/AeStripe")',
        $uploadDirectory . '/base.tar', $uploadDirectory . '/base', $upgrade]);
    check($status === 0 && !file_exists($upgrade . '/AeStripe/vendor/stripe-php'), 'The installed upgrade fixture predates the SDK');
    foreach (['installed/StripeSaved', 'absent', 'upgraded/extensions/Gateways/AeStripe'] as $index => $installedCopy) {
        $candidate = $uploadDirectory . '/candidate-' . $index;
        [$status, $output] = $uploadProcess(['python3', '-c',
            'import sys, zipfile; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])',
            $uploadDirectory . '/AeStripe.zip', $candidate]);
        check($status === 0, 'Each upload has a fresh extraction: ' . $output);
        if ($index === 2) {
            $destination = $uploadDirectory . '/' . $installedCopy;
            [$status, $output] = $uploadProcess(['python3', '-c',
                'import shutil, sys; shutil.copytree(sys.argv[1], sys.argv[2], dirs_exist_ok=True)',
                $candidate . '/AeStripe', $destination]);
            check($status === 0, 'Upgrade copies files into the installed directory: ' . $output);
        }
        [$status, $output] = $uploadProcess([PHP_BINARY, '-n', '-d', 'auto_prepend_file=' . __DIR__ . '/entered.php', __DIR__ . '/native-upload-probe.php',
            $uploadDirectory . '/' . $installedCopy, $candidate . '/AeStripe', $unscoped, (string) $index]);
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
