<?php
declare(strict_types=1);

namespace App\Backup;

/** Brak powiadomień (BACKUP_NOTIFY_EMAIL nieustawione, np. lokalnie). */
final class NullNotifier implements Notifier
{
    public function send(string $subject, string $body): bool
    {
        return true;
    }
}
