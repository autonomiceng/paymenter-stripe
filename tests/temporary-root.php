<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Temporary test trees: each process removes the directory it created when it exits, after a passing run, a
// failing run, an uncaught exception or an exit. Removal stays inside that directory and never follows a link.
if (!class_exists('TemporaryRoot', false)) {
    final class TemporaryRoot
    {
        private bool $removed = false;
        private readonly int $owner;

        private function __construct(public readonly string $path) { $this->owner = getmypid(); }

        /** Create a private directory in the system temporary directory, owned by this process. */
        public static function create(string $prefix): string
        {
            $path = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(6));
            if (!mkdir($path, 0700)) throw new RuntimeException('Could not create the temporary test directory ' . $path);
            $owned = new self($path);
            // Remove it after every other exit handler, including the framework's. If a handler exits first, the
            // remaining handlers are skipped and freeing this closure runs the destructor instead.
            register_shutdown_function(static function () use ($owned) { register_shutdown_function([$owned, 'remove']); });
            return $path;
        }

        /** A writable Paymenter root whose code is linked from the cached release. Every harness boots from one. */
        public static function paymenter(string $release, string $prefix, bool $ownThemes = false): string
        {
            $root = self::create($prefix);
            foreach (['bootstrap/cache', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'extensions/Gateways'] as $path) mkdir($root . '/' . $path, 0700, true);
            if ($ownThemes) mkdir($root . '/themes', 0700);
            foreach (['app', 'config', 'database', 'routes', 'vendor', 'resources', 'public', 'lang', $ownThemes ? 'themes/default' : 'themes'] as $path) symlink($release . '/' . $path, $root . '/' . $path);
            foreach (['bootstrap/app.php', 'bootstrap/providers.php'] as $path) copy($release . '/' . $path, $root . '/' . $path);
            // Ignition is a development package that records every query, log entry and job. No production install loads it.
            $composer = json_decode(file_get_contents($release . '/composer.json'), true, 64, JSON_THROW_ON_ERROR);
            $composer['extra']['laravel']['dont-discover'][] = 'spatie/laravel-ignition';
            file_put_contents($root . '/composer.json', json_encode($composer, JSON_THROW_ON_ERROR));
            return $root;
        }

        public function remove(): void
        {
            if ($this->removed || getmypid() !== $this->owner) return;
            $this->removed = true;
            self::removeInside($this->path, $this->path);
        }

        public function __destruct() { $this->remove(); }

        private static function removeInside(string $root, string $path): void
        {
            if ($path !== $root && !str_starts_with($path, $root . '/')) throw new RuntimeException('Refusing to remove a path outside ' . $root);
            // A link is removed itself, so its target (the cached release or another tree) is never entered.
            if (is_link($path) || is_file($path)) { unlink($path); return; }
            if (!is_dir($path)) return;
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') self::removeInside($root, $path . '/' . $entry);
            }
            rmdir($path);
        }
    }
}
