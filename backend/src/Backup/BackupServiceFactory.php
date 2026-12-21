<?php
declare(strict_types=1);

namespace App\Backup;

use App\Config;
use App\Database;
use App\Support\Clock;

/**
 * Jedno miejsce odczytu BACKUP_DIR i BACKUP_NOTIFY_EMAIL - cron (bin/backup.php) i przycisk w panelu admina
 * muszą pisać do tego samego katalogu i powiadamiać tak samo.
 */
final class BackupServiceFactory
{
    /**
     * @param array<string, mixed> $env zmienne konfiguracji ($_ENV + $_SERVER)
     * @param string $apiRoot folder api/ na serwerze (lokalnie backend/)
     * @throws \RuntimeException gdy BACKUP_NOTIFY_EMAIL nie jest poprawnym adresem
     */
    public static function create(Config $config, Database $db, Clock $clock, array $env, string $apiRoot): BackupService
    {
        $email = self::notifyEmail($env);
        $notifier = $email === null ? new NullNotifier() : new PhpMailNotifier($email);
        return new BackupService($db, $config->uploadDir, self::backupDir($env, $apiRoot), $clock, $notifier, self::fallbackDir($apiRoot));
    }

    /**
     * BACKUP_DIR tak, jak podano (względną ścieżkę odrzuca BackupService z czytelnym komunikatem),
     * a bez niego katalog obok folderu strony.
     *
     * @param array<string, mixed> $env
     */
    public static function backupDir(array $env, string $apiRoot): string
    {
        $dir = (string) ($env['BACKUP_DIR'] ?? '');
        return trim($dir) !== '' ? $dir : BackupDir::default($apiRoot);
    }

    /** Podpowiedź przy open_basedir: katalog wewnątrz folderu strony, chroniony przez api/backups/.htaccess. */
    public static function fallbackDir(string $apiRoot): string
    {
        return $apiRoot . '/backups';
    }

    /**
     * @param array<string, mixed> $env
     * @return ?string adres do powiadomień; null = bez powiadomień
     * @throws \RuntimeException gdy adres jest niepoprawny
     */
    public static function notifyEmail(array $env): ?string
    {
        $email = trim((string) ($env['BACKUP_NOTIFY_EMAIL'] ?? ''));
        if ($email === '') {
            return null;
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \RuntimeException('BACKUP_NOTIFY_EMAIL nie jest poprawnym adresem e-mail.');
        }
        return $email;
    }
}
