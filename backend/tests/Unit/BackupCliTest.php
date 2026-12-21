<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** bin/backup.php: BACKUP_DIR musi być bezwzględny, a podpowiedź przy open_basedir podaje dokładną ścieżkę <api>/backups. */
final class BackupCliTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/backup-cli-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /** @return array{int, string, string} kod wyjścia, stdout, stderr */
    private function runBackup(string $backupDir): array
    {
        $env = [
            'PATH' => (string) getenv('PATH'),
            'APP_ENV' => 'dev',
            // Sterownik łączy się leniwie, a oba sprawdzenia katalogu kopii wypadają przed pierwszym zapytaniem.
            'MONGO_URI' => 'mongodb://127.0.0.1:1',
            'MONGO_DB' => 'przedszkole_backup_cli',
            'JWT_SECRET' => str_repeat('s', 32),
            'UPLOAD_DIR' => $this->dir,
            'BACKUP_DIR' => $backupDir,
            'BACKUP_NOTIFY_EMAIL' => '',
        ];
        $command = [PHP_BINARY, self::apiRoot() . '/bin/backup.php', '--force'];
        // Katalog roboczy = katalog tymczasowy testu: względna ścieżka nie może niczego utworzyć w repozytorium.
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->dir, $env);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    }

    private static function apiRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    public function testRelativeBackupDirIsRejectedWithAbsoluteSuggestion(): void
    {
        [$code, $stdout, $stderr] = $this->runBackup('backups');

        self::assertSame(1, $code, $stdout . $stderr);
        self::assertStringContainsString('Kopia zapasowa NIEUDANA', $stderr);
        self::assertStringContainsString('BACKUP_DIR musi być ścieżką bezwzględną', $stderr);
        self::assertStringContainsString('BACKUP_DIR=' . self::apiRoot() . '/backups', $stderr);
        self::assertDirectoryDoesNotExist($this->dir . '/backups');
    }

    public function testUnwritableBackupDirHintNamesExactFallbackPath(): void
    {
        file_put_contents($this->dir . '/plik', 'to nie katalog');

        [$code, $stdout, $stderr] = $this->runBackup($this->dir . '/plik/backups');

        self::assertSame(1, $code, $stdout . $stderr);
        self::assertStringContainsString('open_basedir', $stderr);
        self::assertStringContainsString('BACKUP_DIR=' . self::apiRoot() . '/backups', $stderr);
    }
}
