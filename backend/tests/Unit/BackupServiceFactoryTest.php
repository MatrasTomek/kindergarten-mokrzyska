<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Backup\BackupDir;
use App\Backup\BackupServiceFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Wspólne odczytanie BACKUP_DIR i BACKUP_NOTIFY_EMAIL dla crona (bin/backup.php) i panelu admina. */
final class BackupServiceFactoryTest extends TestCase
{
    private const API_ROOT = '/home/login/przedszkole/api';

    public function testBackupDirFromEnvIsUsedAsGiven(): void
    {
        // Względną ścieżkę odrzuca BackupService z czytelnym komunikatem - fabryka jej nie poprawia.
        self::assertSame('/srv/kopie', BackupServiceFactory::backupDir(['BACKUP_DIR' => '/srv/kopie'], self::API_ROOT));
        self::assertSame('kopie', BackupServiceFactory::backupDir(['BACKUP_DIR' => 'kopie'], self::API_ROOT));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function emptyBackupDir(): iterable
    {
        yield 'brak' => [[]];
        yield 'pusty' => [['BACKUP_DIR' => '']];
        yield 'spacje' => [['BACKUP_DIR' => '  ']];
    }

    /** @param array<string, mixed> $env */
    #[DataProvider('emptyBackupDir')]
    public function testEmptyBackupDirFallsBackToDefault(array $env): void
    {
        self::assertSame(BackupDir::default(self::API_ROOT), BackupServiceFactory::backupDir($env, self::API_ROOT));
        self::assertSame('/home/login/przedszkole-backups', BackupServiceFactory::backupDir($env, self::API_ROOT));
    }

    public function testFallbackDirIsInsideApiRoot(): void
    {
        self::assertSame(self::API_ROOT . '/backups', BackupServiceFactory::fallbackDir(self::API_ROOT));
    }

    public function testNotifyEmail(): void
    {
        self::assertNull(BackupServiceFactory::notifyEmail([]));
        self::assertNull(BackupServiceFactory::notifyEmail(['BACKUP_NOTIFY_EMAIL' => ' ']));
        self::assertSame('wlasciciel@example.pl', BackupServiceFactory::notifyEmail(['BACKUP_NOTIFY_EMAIL' => ' wlasciciel@example.pl ']));
    }

    public function testInvalidNotifyEmailIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('BACKUP_NOTIFY_EMAIL nie jest poprawnym adresem e-mail.');

        BackupServiceFactory::notifyEmail(['BACKUP_NOTIFY_EMAIL' => 'to-nie-adres']);
    }
}
