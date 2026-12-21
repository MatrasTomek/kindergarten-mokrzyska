<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\FakeMongoUri;

/** Skrypty bin/ wypisują błąd połączenia bez MONGO_URI - na OVH STDERR crona trafia do e-maila. */
final class CliRedactionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cli-redaction-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /** @return array{int, string, string} kod wyjścia, stdout, stderr */
    private function runScript(string $script, string ...$args): array
    {
        $root = dirname(__DIR__, 2);
        $env = [
            'PATH' => (string) getenv('PATH'),
            'APP_ENV' => 'dev',
            'MONGO_URI' => FakeMongoUri::build('u:pa/ss', 'db.x.net'),
            'MONGO_DB' => 'przedszkole_cli_redaction',
            'JWT_SECRET' => str_repeat('s', 32),
            'UPLOAD_DIR' => $this->dir,
            'BACKUP_DIR' => $this->dir . '/backups',
        ];
        $command = array_merge([PHP_BINARY, $root . '/bin/' . $script], $args);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    }

    private function assertRedactedFailure(int $code, string $stdout, string $stderr): void
    {
        self::assertSame(1, $code, $stdout . $stderr);
        self::assertStringNotContainsString('pa/ss', $stdout . $stderr);
        self::assertStringNotContainsString('u:pa', $stdout . $stderr);
        self::assertStringContainsString('zakodować jako %XX', $stderr); // komunikat błędu połączenia, nie brak zmiennej
    }

    public function testRestoreBackupHidesUriOnConnectError(): void
    {
        // Pusty plik env: zmienne środowiska mają pierwszeństwo (Dotenv immutable).
        file_put_contents($this->dir . '/empty.env', '');
        $envFile = str_repeat('../', substr_count(dirname(__DIR__, 2), '/')) . ltrim($this->dir, '/') . '/empty.env';

        $this->assertRedactedFailure(...$this->runScript('restore-backup.php', '--env-file=' . $envFile, '--archive=' . $this->dir . '/brak.tar'));
    }

    public function testRestoreBackupHidesPasswordOnEnvSyntaxError(): void
    {
        // Spacja w niecytowanej wartości: Dotenv cytuje fragment linii w wyjątku, zanim MONGO_URI jest znany.
        file_put_contents($this->dir . '/bad.env', 'MONGO_URI=' . FakeMongoUri::build('u:pa ss', 'db.x.net') . "\n");
        $envFile = str_repeat('../', substr_count(dirname(__DIR__, 2), '/')) . ltrim($this->dir, '/') . '/bad.env';

        [$code, $stdout, $stderr] = $this->runScript('restore-backup.php', '--env-file=' . $envFile, '--archive=' . $this->dir . '/brak.tar');

        self::assertSame(1, $code, $stdout . $stderr);
        self::assertStringNotContainsString('pa ss', $stdout . $stderr);
        self::assertStringContainsString('pliku env', $stderr);
    }

    public function testBackupHidesUriOnConnectError(): void
    {
        $this->assertRedactedFailure(...$this->runScript('backup.php', '--force'));
    }

    public function testCleanupUploadsHidesUriOnConnectError(): void
    {
        $this->assertRedactedFailure(...$this->runScript('cleanup-uploads.php', '--dry-run'));
    }
}
