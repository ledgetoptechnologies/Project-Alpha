<?php
// Runs idempotent schema checks once per container instead of on every request.
// Even a no-op CREATE TABLE IF NOT EXISTS is written to the binlog and fsynced, and a failing
// ALTER TABLE takes a metadata lock, so per-request DDL makes every page slow on slow storage
// and queues requests behind any long transaction on the same table.

/** Marker path that changes when the database or any of the schema files change. */
function pa_schema_once_marker(string $databaseKey, array $schemaFiles, ?string $dir = null): string
{
    $hashes = array_map(static fn(string $file): string => (string)@md5_file($file), $schemaFiles);
    return rtrim($dir ?? sys_get_temp_dir(), '/\\') . '/pa-schema-' . md5($databaseKey . '|' . implode('|', $hashes)) . '.done';
}

/** Runs $ensure unless the marker exists; writes the marker only when $ensure finishes without throwing. */
function pa_run_schema_once(string $marker, callable $ensure): bool
{
    if (is_file($marker)) {
        return false;
    }
    $ensure();
    @file_put_contents($marker, date('c'));
    return true;
}
