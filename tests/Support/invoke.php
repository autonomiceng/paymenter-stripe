<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.

/**
 * Calls an extension method by name wherever it lives: on the gateway, on an extension object the gateway holds, or as
 * a static method of an extension class. Exactly one must match, so a method that moves to a class keeps its tests
 * unchanged, and a copy left behind fails here.
 */
function invoke(object $gateway, string $method, mixed ...$args): mixed
{
    static $statics;
    $prefix = 'Paymenter\\Extensions\\Gateways\\AeStripe\\';
    if ($statics === null) {
        // Class files only (PSR-4 paths start upper case); the gateway and its traits are reached through the gateway.
        $root = dirname(__DIR__, 2) . '/extension/AeStripe/';
        $statics = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen($root));
            if (!preg_match('#\A[A-Z]\w*(?:/[A-Z]\w*)*\.php\z#', $path) || $path === 'AeStripe.php' || str_starts_with($path, 'Concerns/')) continue;
            preg_match_all('/\bstatic\s+function\s+(\w+)\s*\(/', file_get_contents($file->getPathname()), $names);
            foreach ($names[1] as $name) $statics[$name][] = $prefix . strtr(substr($path, 0, -4), '/', '\\');
        }
    }
    $targets = method_exists($gateway, $method) ? [$gateway] : [];
    // A test subclass of the gateway does not list the gateway's private objects, so each class in the chain is read.
    for ($class = new ReflectionObject($gateway); $class; $class = $class->getParentClass()) {
        foreach ($class->getProperties() as $property) {
            if ($property->class !== $class->name) continue;
            $value = $property->isInitialized($gateway) ? $property->getValue($gateway) : null;
            if (is_object($value) && str_starts_with($value::class, $prefix) && method_exists($value, $method)) $targets[] = $value;
        }
    }
    array_push($targets, ...$statics[$method] ?? []);
    if (count($targets) !== 1) {
        throw new LogicException('invoke: ' . $method . ' matches ' . (count($targets) ?: 'none'));
    }
    return (new ReflectionMethod($targets[0], $method))->invokeArgs(is_object($targets[0]) ? $targets[0] : null, $args);
}
