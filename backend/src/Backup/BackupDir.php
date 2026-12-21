<?php
declare(strict_types=1);

namespace App\Backup;

final class BackupDir
{
    /**
     * Domyślny katalog kopii obok folderu strony (jak EnvFile::outsideWebRoot), poza zasięgiem serwera WWW:
     * /home/login/przedszkole/api → /home/login/przedszkole-backups.
     */
    public static function default(string $apiRoot): string
    {
        $site = dirname($apiRoot);
        return dirname($site) . '/' . basename($site) . '-backups';
    }
}
