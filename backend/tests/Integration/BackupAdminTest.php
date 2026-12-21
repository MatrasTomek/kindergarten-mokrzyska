<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\AppFactory;
use Psr\Http\Message\ResponseInterface;
use Tests\ApiTestCase;

/** GET/POST /api/admin/backup: stan kopii i przycisk „Zrób kopię teraz” w panelu (tylko admin). */
final class BackupAdminTest extends ApiTestCase
{
    private string $tmp;
    private string $backupDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/przedszkole-backup-admin-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        $this->backupDir = $this->tmp . '/backups';
        $this->useEnv(['BACKUP_DIR' => $this->backupDir]);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->tmp);
        parent::tearDown();
    }

    /** @param array<string, string> $env */
    private function useEnv(array $env): void
    {
        $this->app = AppFactory::create($this->config, $this->db, $this->clock, dirname(__DIR__, 2), $env);
    }

    private function assertError(ResponseInterface $res, int $status, string $code): string
    {
        $body = (string) $res->getBody();
        self::assertSame($status, $res->getStatusCode(), $body);
        $error = $this->json($res)['error'];
        self::assertSame($code, $error['code']);
        self::assertStringNotContainsString('mongodb://', $body);
        self::assertStringNotContainsString($this->tmp, $body);
        self::assertStringNotContainsString($this->uploadDir, $body);
        return $error['message'];
    }

    /** @return iterable<string, array{string}> */
    public static function methods(): iterable
    {
        yield 'stan' => ['GET'];
        yield 'kopia' => ['POST'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('methods')]
    public function testAnonymousIsRejected(string $method): void
    {
        self::assertSame(401, $this->request($method, '/api/admin/backup')->getStatusCode());
        self::assertDirectoryDoesNotExist($this->backupDir);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('methods')]
    public function testUserRoleIsForbidden(string $method): void
    {
        $res = $this->request($method, '/api/admin/backup', token: $this->token('user'));

        self::assertSame(403, $res->getStatusCode());
        self::assertDirectoryDoesNotExist($this->backupDir);
    }

    public function testStatusWithoutBackupsIsEmpty(): void
    {
        $res = $this->request('GET', '/api/admin/backup', token: $this->token());

        self::assertSame(200, $res->getStatusCode());
        self::assertSame(['lastBackupAt' => null, 'archive' => null, 'nextDueAt' => null], $this->json($res));
    }

    public function testPostCreatesBackupAndStatusShowsIt(): void
    {
        file_put_contents($this->uploadDir . '/zdjecie.webp', 'obraz');
        $token = $this->token();

        $res = $this->request('POST', '/api/admin/backup', token: $token);

        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $size = filesize($this->backupDir . '/backup-2026-10-15.tar');
        self::assertSame([
            'status' => 'done',
            'archive' => ['name' => 'backup-2026-10-15.tar', 'sizeBytes' => $size],
            'files' => 1,
            'mailSent' => false, // BACKUP_NOTIFY_EMAIL nieustawione - nic nie wysłano
        ], $this->json($res));

        $status = $this->request('GET', '/api/admin/backup', token: $token);
        self::assertSame(200, $status->getStatusCode());
        self::assertSame([
            'lastBackupAt' => '2026-10-15T12:00:00+02:00',
            'archive' => ['name' => 'backup-2026-10-15.tar', 'sizeBytes' => $size],
            // 13 dni 12 godzin, przez zmianę czasu na zimowy (25.10) - jak liczy BackupService
            'nextDueAt' => '2026-10-29T00:00:00+01:00',
        ], $this->json($status));
    }

    public function testStatusWithoutArchiveOnServerStillShowsDates(): void
    {
        $this->request('POST', '/api/admin/backup', token: $this->token());
        unlink($this->backupDir . '/backup-2026-10-15.tar'); // właściciel pobrał i usunął plik

        $json = $this->json($this->request('GET', '/api/admin/backup', token: $this->token()));

        self::assertSame('2026-10-15T12:00:00+02:00', $json['lastBackupAt']);
        self::assertNull($json['archive']);
        self::assertSame('2026-10-29T00:00:00+01:00', $json['nextDueAt']);
    }

    public function testStatusIgnoresArchiveNameOutsideBackupDir(): void
    {
        mkdir($this->backupDir, 0700, true);
        file_put_contents($this->tmp . '/backup-2026-01-01.tar', 'poza katalogiem kopii');
        file_put_contents(
            $this->backupDir . '/last-backup.json',
            json_encode(['createdAt' => '2026-10-01T10:00:00+02:00', 'archive' => '../backup-2026-01-01.tar'])
        );

        $json = $this->json($this->request('GET', '/api/admin/backup', token: $this->token()));

        self::assertSame('2026-10-01T10:00:00+02:00', $json['lastBackupAt']);
        self::assertNull($json['archive']);
    }

    public function testPostWhileAnotherBackupRunsReturnsConflict(): void
    {
        mkdir($this->backupDir, 0700, true);
        $lock = fopen($this->backupDir . '/.lock', 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $res = $this->request('POST', '/api/admin/backup', token: $this->token());
        } finally {
            fclose($lock);
        }

        $message = $this->assertError($res, 409, 'BACKUP_RUNNING');
        self::assertStringContainsString('Inna kopia jest w trakcie', $message);
        self::assertSame([], glob($this->backupDir . '/backup-*') ?: []);
    }

    public function testFailedBackupReturnsServerErrorWithoutPaths(): void
    {
        rmdir($this->uploadDir); // brak uploads: kopia byłaby niepełna

        try {
            $res = $this->request('POST', '/api/admin/backup', token: $this->token());
        } finally {
            mkdir($this->uploadDir); // tearDown ApiTestCase usuwa ten katalog
        }

        $message = $this->assertError($res, 500, 'BACKUP_FAILED');
        self::assertStringContainsString('Katalog uploads', $message);
        self::assertStringContainsString('nie istnieje', $message);
    }

    public function testUnwritableBackupDirMessageHidesServerPaths(): void
    {
        file_put_contents($this->tmp . '/plik', 'to nie katalog');
        $this->useEnv(['BACKUP_DIR' => $this->tmp . '/plik/backups']);

        $res = $this->request('POST', '/api/admin/backup', token: $this->token());

        $message = $this->assertError($res, 500, 'BACKUP_FAILED');
        self::assertStringContainsString('open_basedir', $message);
        self::assertStringNotContainsString(dirname(__DIR__, 2), $message); // podpowiedź <api>/backups
    }

    public function testInvalidNotifyEmailIsReportedWithoutRunningBackup(): void
    {
        $this->useEnv(['BACKUP_DIR' => $this->backupDir, 'BACKUP_NOTIFY_EMAIL' => 'to-nie-adres']);

        $res = $this->request('POST', '/api/admin/backup', token: $this->token());

        self::assertSame('BACKUP_NOTIFY_EMAIL nie jest poprawnym adresem e-mail.', $this->assertError($res, 500, 'BACKUP_FAILED'));
        self::assertDirectoryDoesNotExist($this->backupDir);
    }

    public function testOtherRoutesWorkWithInvalidBackupConfig(): void
    {
        // Konfiguracja kopii jest czytana dopiero przy /api/admin/backup, nie przy starcie aplikacji.
        $this->useEnv(['BACKUP_NOTIFY_EMAIL' => 'to-nie-adres']);

        self::assertSame(200, $this->request('GET', '/api/health')->getStatusCode());
    }
}
