<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use Illuminate\Support\Facades\{Artisan, DB};

/**
 * Create the native schema: Paymenter's migrations, then AeStripe's. Every process of one native matrix run builds the
 * same schema, so the matrix names a file in PAY_NATIVE_SCHEMA. The first process to finish migrating writes the
 * database there as SQL and later processes load it instead of migrating again. A process started alone migrates.
 */
function nativeSchema(): void
{
    $copy = getenv('PAY_NATIVE_SCHEMA');
    if ($copy && is_file($copy)) {
        DB::unprepared(file_get_contents($copy));
        return;
    }
    Artisan::call('migrate', ['--force' => true]);
    foreach (glob(__DIR__ . '/../../extension/AeStripe/database/migrations/*.php') as $migration) (require $migration)->up();
    if (!$copy) return;
    // Cases start side by side; each writes the same bytes and the rename makes the copy whole before anyone reads it.
    if (file_put_contents($copy . '.' . getmypid(), $sql = nativeSchemaSql()) !== strlen($sql)) throw new RuntimeException('The shared native schema was not written whole');
    rename($copy . '.' . getmypid(), $copy);
}

/** The in-memory database as SQL: tables first, then indexes and triggers, then every row and AUTOINCREMENT counter. */
function nativeSchemaSql(): string
{
    $pdo = DB::connection()->getPdo();
    $objects = $pdo->query("select type, name, sql from sqlite_master where sql is not null and name not like 'sqlite_%' order by type <> 'table', rowid")
        ->fetchAll(PDO::FETCH_ASSOC);
    $sql = array_map(fn ($object) => $object['sql'] . ';', $objects);
    $tables = array_column(array_filter($objects, fn ($object) => $object['type'] === 'table'), 'name');
    foreach ([...$tables, 'sqlite_sequence'] as $table) {
        $columns = array_column($pdo->query('pragma table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!$columns) continue;
        // Inserting the rows above moved the counters; restore them as the migrations left them.
        if ($table === 'sqlite_sequence') $sql[] = 'delete from sqlite_sequence;';
        $names = '"' . implode('", "', $columns) . '"';
        $values = implode(" || ', ' || ", array_map(fn ($column) => 'quote("' . $column . '")', $columns));
        array_push($sql, ...$pdo->query("select 'insert into \"$table\" ($names) values (' || $values || ');' from \"$table\" order by rowid")
            ->fetchAll(PDO::FETCH_COLUMN));
    }
    return implode("\n", $sql) . "\n";
}
