<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/config/schema_once.php';

final class SchemaOnceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pa-schema-once-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    public function testSchemaChecksRunOnceAndNotOnLaterRequests(): void
    {
        $file = $this->dir . '/schema.php';
        file_put_contents($file, 'v1');
        $runs = 0;
        $ensure = static function () use (&$runs): void { $runs++; };

        $marker = pa_schema_once_marker('db/app', [$file], $this->dir);
        self::assertTrue(pa_run_schema_once($marker, $ensure));
        self::assertFalse(pa_run_schema_once(pa_schema_once_marker('db/app', [$file], $this->dir), $ensure));
        self::assertSame(1, $runs);

        // A new schema version or another database runs the checks again.
        file_put_contents($file, 'v2');
        self::assertTrue(pa_run_schema_once(pa_schema_once_marker('db/app', [$file], $this->dir), $ensure));
        self::assertTrue(pa_run_schema_once(pa_schema_once_marker('db/other', [$file], $this->dir), $ensure));
        self::assertSame(3, $runs);
    }

    public function testFailedChecksAreRetriedOnTheNextRequest(): void
    {
        $marker = pa_schema_once_marker('db/app', [], $this->dir);
        try {
            pa_run_schema_once($marker, static function (): void { throw new RuntimeException('database not ready'); });
            self::fail('The failure must reach the caller.');
        } catch (RuntimeException $e) {
            self::assertFileDoesNotExist($marker);
        }
        self::assertTrue(pa_run_schema_once($marker, static function (): void {}));
    }

    public function testBootstrapGuardsItsSchemaDdl(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 2) . '/src/config/bootstrap.php');
        $guard = strpos($source, 'pa_run_schema_once(');
        self::assertNotFalse($guard);
        self::assertGreaterThan($guard, strpos($source, 'CREATE TABLE IF NOT EXISTS users'));
        self::assertGreaterThan($guard, strpos($source, 'ALTER TABLE users ADD COLUMN'));
    }
}
